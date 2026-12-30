<?php
// Path: tools/backup-restore-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Self-test for the portal's own backup and restore 📦🧪 (#577, #578, #579, #472)
 * -----------------------------------------------------------------------------
 * `Portal\Core\DbBackup` is the code that stands between a customer and losing
 * their data. A restore runs when something has already gone wrong, and a
 * backup that cannot be put back is found out on the one day it is needed. So
 * this script takes REAL snapshots of a real database with the real class,
 * damages the database, puts the snapshot back, and then compares EVERY VALUE
 * OF EVERY TABLE with how it stood before.
 *
 * THE COMPARISON SHARES NO CODE WITH THE CLASS. `brs_fingerprint()` below asks
 * the database for every value itself, over its own connection. If it borrowed
 * the class's reading or writing, the two could agree by making the same
 * mistake.
 *
 * WHAT IT NEEDS, AND WHY IT REFUSES RATHER THAN SKIPS
 *   A throwaway MySQL database whose name starts with `selftest_`, built from
 *   `web/_sql/full_schema.sql`, and nothing else in it. For example:
 *
 *       docker run --rm -d --name brs-mysql -e MYSQL_ROOT_PASSWORD=secret \
 *         -p 127.0.0.1:3307:3306 mysql:8.0.36
 *       docker exec brs-mysql mysql -uroot -psecret -e "CREATE DATABASE selftest_backup;
 *         CREATE USER 'brs'@'%' IDENTIFIED BY 'brs-pw';
 *         GRANT ALL PRIVILEGES ON selftest_backup.* TO 'brs'@'%';"
 *       docker exec -i brs-mysql mysql -ubrs -pbrs-pw selftest_backup < web/_sql/full_schema.sql
 *
 *       SELFTEST_DB_NAME=selftest_backup SELFTEST_DB_PORT=3307 SELFTEST_DB_USER=brs \
 *       SELFTEST_DB_PASS=brs-pw php tools/backup-restore-selftest.php
 *
 *   Give it a database user with rights on that ONE database, as a shared host
 *   does: several proofs are about what such a user is allowed to do. Without a
 *   database it stops with a message and exit code 2. A test that did not run
 *   has proved nothing, and must never read as a pass.
 *
 *   Settings (the same names as tools/feed-importer-selftest.php):
 *     SELFTEST_DB_HOST (default 127.0.0.1)   SELFTEST_DB_PORT (default 3306)
 *     SELFTEST_DB_USER (default root)        SELFTEST_DB_PASS (default empty)
 *     SELFTEST_DB_NAME (required; must start with selftest_)
 *
 *   Options:
 *     --only=1,5,12     run just these proofs
 *     --rows=60000      rows in the large table (proofs 5, 7, 9 and 11)
 *     --memory=32M      the memory limit proof 5 runs under
 *     --write-samples   write the two sample files that
 *                       tools/audit-checks/check_backup_column_types.py checks
 *                       against the schemas, then stop
 *
 * WHAT IT DOES TO THE DATABASE
 *   It adds rows whose identity numbers are 970000 or higher, makes a few
 *   scratch tables (names containing "Brs"), and removes all of them again.
 *   Before every proof it puts the database back to its starting state and
 *   CHECKS that it has; if it cannot, it stops, because every result after
 *   that would be about some other database. Its snapshots go in a scratch
 *   folder under the system's temporary folder, removed at the end.
 *
 * NO CHECK HERE DEPENDS ON TODAY'S DATE. The dates in the rows below are only
 * values to carry; nothing compares them with the clock. The proofs that do
 * use the clock (7 and 19, a folder name that is already taken; 12, how old an
 * unfinished folder is) work their times out from "now".
 *
 * THE PROOFS (numbered as in the plan for roll-out package G)
 *    1  Imported calendar events with awkward raw bytes               (#577)
 *    2  All nine tables whose rows point at their own table; a ring of
 *       two rows; a row pointing at itself                             (#578)
 *    3  The same, with "last changed" dates that must not be re-stamped
 *    4  The rehearsal says no to a snapshot the restore refuses and yes to
 *       one it accepts, and changes nothing either time
 *    5  A large table under a fixed memory limit                       (#579)
 *    6  A snapshot in the OLD form still restores (written here by a frozen
 *       copy of the old writer)
 *    7  A snapshot that fails or is killed: nothing counts it as a backup
 *    8  A table file cut short is refused before anything is touched
 *    9  A restore that fails, or is killed half way, changes nothing   (#472)
 *   10  Moments in TIMESTAMP columns survive a change of time zone,
 *       including the night the clocks go back
 *   11  A record saved WHILE a snapshot runs is in it whole or not at all
 *   12  prune() keeps finished snapshots and never removes a fresh
 *       unfinished one or a folder it did not make
 *   13  A table whose rows point at each other with the strict kind of link
 *   14  A column type the backup has not been taught is refused, and every
 *       type it has been taught comes back identical
 *   16  A link between two tables added AFTER the snapshot was taken (as a
 *       migration does): a pointer at a row that is gone is emptied and
 *       counted where the link's own rule says so, and refused otherwise
 *   17  Putting ONE table back: self-pointing rows, and rows the database
 *       now calls duplicates
 *   18  A restore never says yes while the database SAYS it changed a value:
 *       a column changed after the snapshot, on a connection the host left
 *       loose, and on one with the database's notes switched off; a change
 *       noted only when a pointer is filled in; dates of zero and a row
 *       numbered 0 come back exactly; the connection's own settings are put
 *       back afterwards. (The changes the database makes WITHOUT a word are
 *       listed in the class's header; nothing can refuse those.)
 *   19  Names and folders: a snapshot outside the backups folder, odd names
 *       sent by a browser, Delete and a link, a cell the safety net carried
 *       as bytes, a folder name already taken
 *   20  A large row that the database accepts by itself goes back although
 *       smaller rows were waiting to be sent with it; a row larger than the
 *       database's limit is refused in words before it is sent
 *   21  A table the database cannot undo changes to (not InnoDB) is refused
 *       before anything is touched
 *   22  Tables that are NOT in the snapshot and lose rows or pointers when it
 *       is put back: counted and reported, by the rehearsal too, including a
 *       table reached only through another outside table and an outside
 *       table's pointers at itself
 *   23  An undo the database does not confirm: the connection is closed, the
 *       result says so, and nothing has changed. The same when the
 *       connection's own settings cannot be put back after a restore
 *   26  The tables a ONE-table restore refuses by name, because putting
 *       one of them back by itself leaves the rest of the database out of step
 *       with it: the refusal, that it happens before anything is read or
 *       emptied, that a table NOT on the list still goes back, and that a
 *       whole-database restore still puts every one of them back
 *   29  A snapshot SAYS whether it was read at one moment in time, and the
 *       Backup page can say whether anything is really calling the scheduled
 *       job. Reaches, on one server, the state a host set to READ COMMITTED is
 *       in when the isolation line is missing                        (#581)
 *   30  This month's translation counters survive a restore, the larger
 *       figure kept per organisation and counter; earlier months come back
 *       as the snapshot has them; a rehearsal does it and undoes it; a
 *       one-table restore of the counters does it too                (#801)
 *   31  A snapshot taken before migration 290 puts NO remembered map answer
 *       back (it would come back marked a home under the old, plain key),
 *       on a whole restore, its rehearsal and a one-table restore, and
 *       each answer says so                                    (#1037, D-183)
 *   24  A value that is not on its column's list of choices: the snapshot is
 *       taken and SAYS it cannot be put back whole, naming the table, the
 *       column and how many; mended, a new snapshot goes back exactly
 *   35  A restore never e-mails an announcement by itself: a ticked, unsent
 *       one comes back with no "went live" moment, and the answer says so
 *   (The numbers are not in order of running: 5, 7, 9 and 11 need the large
 *   table and run last.)
 *   (15, an older release meeting a new snapshot, was run once by hand against
 *   the release before this change and is recorded in the build's evidence;
 *   it cannot be a standing test because it needs the old code.)
 *
 * WHAT THIS CANNOT TELL YOU
 *   - Anything about MariaDB, or about a real shared host's limits.
 *   - That the backup page works in a browser: this calls the class directly.
 *   - Timings. The row counts are chosen to make faults show, not to measure.
 *
 * Exit: 0 only if every selected proof passed AND the run reached its end
 *       (it prints "REACHED THE END" as its last line; check for that line as
 *       well as the exit code, because a crash can look like a pass).
 *       1 if any proof failed. 2 if it could not run at all.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.3.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/577
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/578
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/579
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

require __DIR__ . '/../web/_core/DbBackup.php';
require __DIR__ . '/../web/_core/OrganisationLogo.php';

use Portal\Core\DbBackup;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/** Every row this test adds has an identity number at or above this. */
const BRS_ID = 970000;
/** The large table's rows start here, so they can be kept between proofs. */
const BRS_BIG_ID = 2000000;
/** A venue the test makes, and a number no venue has: swapping one for the other in a file plants a row the database must refuse. */
const BRS_VENUE = '987654';
const BRS_NO_SUCH_VENUE = '987655';

/** Each table the test adds rows to, and the column its rows are found by. */
const BRS_FIXTURE_TABLES = [
    'tblExternalEventChoices'   => 'choiceID',
    'tblEvents'                 => 'eventID',
    'tblExternalFeeds'          => 'feedID',
    'tblVenueAgreements'        => 'agreementID',
    'tblVenues'                 => 'venueID',
    'tblTasks'                  => 'taskID',
    'tblEventCategories'        => 'categoryID',
    'tblEventSeries'            => 'seriesID',
    'tblEventTypes'             => 'typeID',
    'tblAttendanceServiceTypes' => 'serviceTypeID',
    'tblAssetLoans'             => 'loanID',
    'tblAssets'                 => 'assetID',
    'tblAssetLocations'         => 'locationID',
    'tblGroups'                 => 'groupID',
    'tblAttendanceSessions'     => 'sessionID',
    'tblSettings'               => 'settingID',
    'tblActivityLogs'           => 'logID',
    // Proof 26's own rows. tblTotpBackupCodes is listed BEFORE tblUsers only
    // for tidiness; brs_tidy() switches the link checks off, so the order of
    // this list does not matter.
    'tblTotpBackupCodes'        => 'codeID',
    'tblUsers'                  => 'userID',
    // Proof 27's own organisation (#694). It has to be tidied like the rest, or
    // every later proof compares against a world with an extra organisation in
    // it. tblRestoreHeldRows is NOT here: its heldID starts at 1 and so can
    // never be above BRS_ID, and proof 27 clears its own rows by snapshot name.
    'tblSites'                  => 'siteID',
    // Proof 35's own announcements.
    'tblAnnouncements'          => 'announcementID',
];

/** Scratch tables, children before parents. `brs_types_copy` has no `tbl` prefix ON PURPOSE: the backup leaves it alone. */
// 🩹 If proof 27's section G is killed between its two RENAMEs, the holding
//    table is left as `zzHeldRowsHidden` and every later run starts with no
//    holding table at all. brs_tidy() puts it back, so a killed run does not
//    poison the next one. It is NOT in BRS_SCRATCH_TABLES, which are DROPPED.
function brs_unhideHeldRows(): void
{
    $writer = Brs::$writer;
    $hidden = $writer->query("SHOW TABLES LIKE 'zzHeldRowsHidden'");
    if ($hidden === false) {
        return;
    }
    $there = $hidden->num_rows > 0;
    $hidden->free();
    if ($there === false) {
        return;
    }
    $writer->query('DROP TABLE IF EXISTS tblRestoreHeldRows');
    $writer->query('RENAME TABLE zzHeldRowsHidden TO tblRestoreHeldRows');
}

const BRS_SCRATCH_TABLES = [
    'tblZzBrsChild', 'tblZzBrsGone', 'tblZzBrsLoose', 'tblZzBrsKept', 'tblZzBrsPair', 'tblAaBrsParent', 'tblAaBrsPairParent',
    'tblZzBrsStrict', 'tblZzBrsFloat', 'tblZzBrsBit', 'tblZzBrsTypes', 'tblZzBrsDrift', 'tblZzBrsZero', 'tblZzBrsChoice',
    'tblZzBrsStamp', 'tblZzBrsLatin', 'tblZzBrsBig', 'tblZzBrsMyisam', 'brs_types_copy',
    'tblZaBrsOnward', 'tblZzBrsSelfOut', 'tblZzBrsSpaces', 'tblZzBrsChoiceB',
];

/** Where the two committed sample files live (see --write-samples). */
const BRS_SAMPLE_DIR = __DIR__ . '/audit-checks/fixtures/backup_format/good';

/** What the run knows as it goes. */
final class Brs
{
    public static mysqli $writer;          // adds, damages and tidies the test's own rows
    public static mysqli $reader;          // the independent reader: compares values, pinned to UTC
    public static string $root = '';       // scratch folder for snapshots
    /** @var array<string, string> */
    public static array $base = [];        // every table as it stood at the start
    /** @var array<string, array<string, array<string, mixed>>> */
    public static array $heldBackBase = []; // the held-back tables' rows at the start: see brs_putHeldBackRows()
    /** @var array<string, string>|null */
    public static ?array $baseBig = null;  // the same, with the large table loaded
    public static int $bigRows = 60000;
    public static string $memory = '32M';
    public static bool $proofOk = true;
    public static int $checks = 0;
    public static bool $sessionLinkAtStart = false;   // see brs_sessionLink()
    /**
     * What `brs_differences()` needs to NAME a difference rather than only the
     * table it is in (#912): for every state of a table that `brs_fingerprint()`
     * has read, keyed by "table + that state's fingerprint", a checksum per
     * COLUMN and (for a table of up to BRS_ROW_DETAIL_LIMIT rows) a checksum
     * per ROW keyed by its primary key. It never decides a verdict — the
     * fingerprint alone does that, exactly as before. It only says where to look.
     *
     * @var array<string, array{pk: list<string>, cols: array<string, int>, rows: array<string, string>|null}>
     */
    public static array $detail = [];
}

/**
 * A table with more rows than this is described by column only in a failure
 * message, never row by row: keeping one checksum per row of proof 5's
 * 60,000-row table for every state it passes through would cost memory for
 * nothing.
 */
const BRS_ROW_DETAIL_LIMIT = 5000;

// =============================================================================
// 🔌 Connections
// =============================================================================

function brs_env(string $name, string $default): string
{
    return getenv($name) !== false ? (string) getenv($name) : $default;
}

/**
 * A connection whose database never confirms an undo. Everything else is the
 * real thing. The class under test must then CLOSE the connection to be sure
 * its unfinished work is undone (proof 23); nothing in the database itself can
 * be made to behave this way on demand.
 */
final class BrsNoUndo extends mysqli
{
    public function rollback(int $flags = 0, ?string $name = null): bool
    {
        return false;
    }
}

/**
 * A connection that can be made to misbehave in two ways nothing in a real
 * database can be made to do on demand. Everything else is the real thing.
 *
 *   $failPutBack  the statement that puts the session's strictness BACK after
 *                 a restore fails (it is the second `SET SESSION sql_mode` on
 *                 the connection; the first, which sets it, works). Proof 23.
 *   $packetSays   what the connection answers when asked for the largest
 *                 message the database takes. The real database then accepts
 *                 a row the class believes is too large, so if the class SENT
 *                 the row the restore would succeed and the proof would fail:
 *                 that is how proof 20 shows the row was refused before it
 *                 was sent.
 */
final class BrsOddDb extends mysqli
{
    public static bool $failPutBack = false;
    public static int $packetSays = 0;
    private int $modeSets = 0;

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        if (self::$failPutBack === true && str_starts_with($query, 'SET SESSION sql_mode') === true && ++$this->modeSets === 2) {
            throw new mysqli_sql_exception('planted by the self-test: this connection will not take its settings back');
        }
        if (self::$packetSays > 0 && $query === 'SELECT @@session.max_allowed_packet') {
            $query = 'SELECT ' . self::$packetSays;
        }
        return parent::query($query, $result_mode);
    }
}

/**
 * A new connection, set up the way the portal sets its own up (utf8mb4,
 * nothing else).
 *
 * @param string               $zone    A time zone to give the session, or '' for the server's.
 * @param class-string<mysqli> $class   mysqli itself, BrsNoUndo or BrsOddDb.
 * @param string               $charset 'utf8mb4' as the portal uses; proof 19 uses 'binary'.
 */
function brs_connect(string $zone = '', string $class = mysqli::class, string $charset = 'utf8mb4'): mysqli
{
    $db = new $class(
        brs_env('SELFTEST_DB_HOST', '127.0.0.1'),
        brs_env('SELFTEST_DB_USER', 'root'),
        brs_env('SELFTEST_DB_PASS', ''),
        brs_env('SELFTEST_DB_NAME', ''),
        (int) brs_env('SELFTEST_DB_PORT', '3306')
    );
    $db->set_charset($charset);
    if ($zone !== '') {
        $db->query("SET time_zone = '" . $db->real_escape_string($zone) . "'");
    }
    return $db;
}

/**
 * Every setting of a connection's session, less the handful the database
 * changes by itself as statements run (found by reading them twice). Two of
 * these are equal only if a restore left the session exactly as it found it.
 *
 * @return array<string, string>
 */
function brs_sessionSettings(mysqli $db): array
{
    $settings = array_column($db->query('SHOW SESSION VARIABLES')->fetch_all(), 1, 0);
    foreach (['identity', 'last_insert_id', 'insert_id', 'statement_id', 'timestamp', 'error_count', 'warning_count'] as $moves) {
        unset($settings[$moves]);
    }
    return $settings;
}

/** The class under test, on a connection of its own, writing to its own scratch folder. */
function brs_backup(string $folder, ?mysqli $db = null): DbBackup
{
    $root = Brs::$root . '/' . $folder;
    if (is_dir($root) === false) {
        mkdir($root, 0750, true);
    }
    return new DbBackup($db ?? brs_connect(), $root);
}

// =============================================================================
// 🔬 The independent reader
// =============================================================================

/**
 * One line per table: how many rows, and a checksum of every value in every
 * row. Two of these are equal only if the two states of the database are.
 *
 * Text and raw bytes are read as HEX(), so bytes that are not valid text and
 * every character set compare exactly. Numbers, dates and times are read as
 * the database writes them, which is exact for every type the product uses
 * (HEX() of a decimal would round it to a whole number first). A TIMESTAMP is
 * read on a connection pinned to UTC, so what is compared is the moment.
 *
 * WHAT IT CANNOT DO: tell two DOUBLE values apart beyond the digits the
 * database prints. No product table has one; proof 14 compares its scratch
 * DOUBLE column inside the database instead.
 *
 * @param array<int, string> $leaveOut Tables not to read. Only proof 20 uses
 *        it, for its one table of very large rows: the database cannot sort
 *        or hex values that size, so that table is compared another way there.
 *
 * @return array<string, string> Table name => "N rows <checksum>".
 */
function brs_fingerprint(array $leaveOut = []): array
{
    $hexTypes = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'binary', 'varbinary',
                 'tinyblob', 'blob', 'mediumblob', 'longblob', 'geometry', 'point', 'bit'];
    $columns  = [];
    $colNames = [];
    $rs = Brs::$reader->query(
        'SELECT c.TABLE_NAME, c.COLUMN_NAME, c.DATA_TYPE FROM information_schema.COLUMNS c '
        . 'JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME '
        . "WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION"
    );
    while (($row = $rs->fetch_row()) !== null) {
        $quoted = '`' . $row[1] . '`';
        // 🔐 THE ONE COLUMN THIS COMPARISON DOES NOT READ (#1137). A whole
        //    restore now moves every account's sign-in number on purpose, so
        //    every whole-restore proof would otherwise go red on it. It is
        //    exempted BY NAME and nothing else is. An exemption that hides a
        //    column must not hide that it stopped changing, so proof 32
        //    reads `tblUsers.signInVersion` itself and requires it to MOVE.
        if ((string) $row[0] === 'tblUsers' && (string) $row[1] === 'signInVersion') {
            $columns['tblUsers'][] = '0';
            $colNames['tblUsers'][] = (string) $row[1];
            continue;
        }
        $columns[(string) $row[0]][] = in_array(strtolower((string) $row[2]), $hexTypes, true) === true ? 'HEX(' . $quoted . ')' : $quoted;
        $colNames[(string) $row[0]][] = (string) $row[1];
    }
    $rs->free();

    // 🔑 Each table's primary key, read fresh every time (a scratch table can
    //    be dropped and made again in another shape). Used ONLY to name a row
    //    in a failure message (#912) — never to decide anything.
    $keys = [];
    $rs = Brs::$reader->query(
        'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE '
        . "WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY TABLE_NAME, ORDINAL_POSITION"
    );
    while (($row = $rs->fetch_row()) !== null) {
        $keys[(string) $row[0]][] = (string) $row[1];
    }
    $rs->free();

    $print = [];
    foreach ($columns as $table => $expressions) {
        if (in_array($table, $leaveOut, true) === true) {
            continue;
        }
        $names   = $colNames[$table] ?? [];
        $pkNames = $keys[$table] ?? [];
        $pkAt    = [];
        foreach ($pkNames as $pkName) {
            $at = array_search($pkName, $names, true);
            if ($at !== false) {
                $pkAt[] = (int) $at;
            }
        }
        $colSums = array_fill(0, count($expressions), 0);
        $rowSums = [];

        // Ordered by every column, so the order rows happen to be stored in
        // cannot change the answer.
        $rs = Brs::$reader->query(
            'SELECT ' . implode(', ', $expressions) . ' FROM `' . $table . '` ORDER BY ' . implode(', ', range(1, count($expressions))),
            MYSQLI_USE_RESULT
        );
        $hash  = hash_init('sha256');
        $count = 0;
        while (($row = $rs->fetch_row()) !== null) {
            $rowText = '';
            foreach ($row as $value) {
                // An empty value and no value at all must not look the same.
                $one = $value === null ? "N\n" : 'S' . $value . "\n";
                hash_update($hash, $one);
                $rowText .= $one;
            }
            hash_update($hash, "--row--\n");
            $count++;

            // 🔎 The naming detail (#912). Each column's checksum is a SUM, so
            //    it does not depend on the order rows come back in, and each
            //    value is summed together with its row's key, so a value that
            //    moved from one row to another still shows. Never a verdict.
            $pkText = '';
            foreach ($pkAt as $at) {
                $pkText .= ($pkText === '' ? '' : ',') . $names[$at] . '=' . ($row[$at] ?? 'NULL');
            }
            foreach ($row as $i => $value) {
                $colSums[$i] += crc32($pkText . "\0" . ($value === null ? "\1N" : 'S' . $value));
            }
            if ($pkAt !== [] && $count <= BRS_ROW_DETAIL_LIMIT) {
                $rowSums[$pkText] = md5($rowText);
            }
        }
        $rs->free();
        $print[$table] = $count . ' rows ' . hash_final($hash);

        $detailKey = $table . ' ' . $print[$table];
        if (isset(Brs::$detail[$detailKey]) === false) {
            $byName = [];
            foreach ($colSums as $i => $sum) {
                $byName[$names[$i] ?? ('column ' . ($i + 1))] = $sum;
            }
            Brs::$detail[$detailKey] = [
                'pk'   => $pkNames,
                'cols' => $byName,
                'rows' => ($pkAt !== [] && $count <= BRS_ROW_DETAIL_LIMIT) ? $rowSums : null,
            ];
        }
    }
    return $print;
}

/**
 * The tables in which two fingerprints differ, as text; empty when they are
 * the same.
 *
 * WHETHER the answer is empty is decided by the fingerprints alone, exactly as
 * it always was. When it is NOT empty, each table is followed by what
 * `brs_whereTheyDiffer()` can say about it — which columns, and which rows by
 * primary key — because "these tables differ: tblUsers" alone sent #912 off to
 * guess. No VALUE is ever printed, only column names and key values, so a
 * failure message cannot carry a person's details.
 */
function brs_differences(array $before, array $after): string
{
    $differ = [];
    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $table) {
        if (($before[$table] ?? 'absent') !== ($after[$table] ?? 'absent')) {
            $differ[] = $table;
        }
    }
    sort($differ);
    $named = [];
    foreach (array_slice($differ, 0, 12) as $table) {
        $where   = brs_whereTheyDiffer((string) $table, $before[$table] ?? null, $after[$table] ?? null);
        $named[] = $table . ($where === '' ? '' : ' (' . $where . ')');
    }
    return implode(', ', $named) . (count($differ) > 12 ? ' and ' . (count($differ) - 12) . ' more' : '');
}

/**
 * Which columns and which rows of one table differ between two of its states,
 * in words; '' when nothing is recorded about one of them (a state that
 * `brs_fingerprint()` did not read in this process). Diagnosis only: nothing
 * ever asks it whether two states are the same.
 */
function brs_whereTheyDiffer(string $table, ?string $before, ?string $after): string
{
    if ($before === null || $after === null) {
        return $before === null ? 'not there before' : 'not there after';
    }
    $was = Brs::$detail[$table . ' ' . $before] ?? null;
    $now = Brs::$detail[$table . ' ' . $after] ?? null;
    if ($was === null || $now === null) {
        return '';
    }
    $parts = [];
    $cols  = [];
    foreach (array_unique(array_merge(array_keys($was['cols']), array_keys($now['cols']))) as $col) {
        if (($was['cols'][$col] ?? null) !== ($now['cols'][$col] ?? null)) {
            $cols[] = (string) $col;
        }
    }
    if ($cols !== []) {
        $parts[] = 'column' . (count($cols) === 1 ? ' ' : 's ') . implode(', ', $cols);
    }
    $list = static fn (array $keys): string => implode('; ', array_slice($keys, 0, 5))
        . (count($keys) > 5 ? ' and ' . (count($keys) - 5) . ' more' : '');
    if ($was['rows'] !== null && $now['rows'] !== null) {
        $changed = [];
        $gone    = [];
        $added   = [];
        foreach ($was['rows'] as $key => $sum) {
            if (isset($now['rows'][$key]) === false) {
                $gone[] = (string) $key;
            } elseif ($now['rows'][$key] !== $sum) {
                $changed[] = (string) $key;
            }
        }
        foreach (array_keys($now['rows']) as $key) {
            if (isset($was['rows'][$key]) === false) {
                $added[] = (string) $key;
            }
        }
        if ($changed !== []) {
            $parts[] = 'changed row' . (count($changed) === 1 ? ' ' : 's ') . $list($changed);
        }
        if ($gone !== []) {
            $parts[] = 'row' . (count($gone) === 1 ? ' ' : 's ') . $list($gone) . ' gone';
        }
        if ($added !== []) {
            $parts[] = 'row' . (count($added) === 1 ? ' ' : 's ') . $list($added) . ' added';
        }
    } elseif ($was['pk'] === [] || $now['pk'] === []) {
        $parts[] = 'no primary key, so its rows cannot be named';
    } else {
        $parts[] = 'more than ' . BRS_ROW_DETAIL_LIMIT . ' rows, so they are not named one by one';
    }
    return implode('; ', $parts);
}

// =============================================================================
// ✅ Reporting
// =============================================================================

function brs_check(bool $ok, string $what, string $detail = ''): bool
{
    Brs::$checks++;
    echo ($ok === true ? '    ok    ' : '    FAIL  ') . $what . "\n";
    if ($ok === false) {
        Brs::$proofOk = false;
        if ($detail !== '') {
            echo '          ' . str_replace("\n", "\n          ", trim($detail)) . "\n";
        }
    }
    return $ok;
}

/** Check the database is exactly as a fingerprint says it should be. */
function brs_checkSame(array $expected, string $what): bool
{
    $differ = brs_differences($expected, brs_fingerprint());
    return brs_check($differ === '', $what, 'these tables differ: ' . $differ);
}

/**
 * Put back the rows a restored table's CASCADE took out of a held-back table.
 *
 * Proof 6 restores an old-form snapshot, which deliberately holds
 * `tblSettings` back — and restoring `tblSites`, which it does NOT hold back,
 * replaces the sites, so `ON DELETE CASCADE` removes any setting row belonging
 * to an organisation. Nothing puts those back, because the table they are in
 * was held back. `restoreAll()` warns about precisely this, and proof 6 checks
 * that it does.
 *
 * SO THIS IS NOT PAPERING OVER THE BEHAVIOUR — the behaviour is proved by the
 * two warning checks. This exists because every proof after 6 compares the
 * whole database against how it stood at the start, and a proof that leaves the
 * world permanently different makes all of them meaningless. The proof that
 * breaks the world is the proof that has to mend it.
 *
 * WHAT IT DELIBERATELY WILL NOT DO, because a mend in a test is a way to hide
 * a fault and this one is bounded on purpose:
 *
 *   - Only rows whose PRIMARY KEY has gone are written back. A row whose VALUES
 *     a proof changed is never touched, so no comparison can be fooled.
 *   - Only the HELD-BACK tables, so nothing else in the database is mended.
 *   - Only a row with at least one FOREIGN-KEY column filled in — that is, one a
 *     CASCADE could have taken. A held-back row with every link empty cannot be
 *     removed by replacing some other table, so if one of THOSE goes missing
 *     that is a real fault and this function leaves it missing for the
 *     comparison to catch. Every seeded settings row has `siteID` empty, so this
 *     bound is what keeps 596 of the 597 rows under full watch.
 *
 * @param array<string, array<string, array<string, mixed>>> $saved As `brs_savedHeldBack()` returns.
 */
function brs_putHeldBackRows(array $saved): int
{
    $put = 0;
    foreach ($saved as $table => $rows) {
        $linkCols = brs_foreignKeyColumns($table);
        foreach ($rows as $keyText => $row) {
            // A row no cascade could have reached is not this function's to mend.
            $couldCascade = false;
            foreach ($linkCols as $linkCol) {
                if (($row[$linkCol] ?? null) !== null) {
                    $couldCascade = true;
                }
            }
            if ($couldCascade === false) {
                continue;
            }
            $where  = [];
            $params = [];
            foreach (brs_primaryKey($table) as $pkCol) {
                $where[]  = '`' . $pkCol . '` = ?';
                $params[] = $row[$pkCol];
            }
            if ($where === []) {
                continue;
            }
            $check = Brs::$writer->prepare('SELECT 1 FROM `' . $table . '` WHERE ' . implode(' AND ', $where));
            $check->bind_param(str_repeat('s', count($params)), ...$params);
            $check->execute();
            $there = $check->get_result()->fetch_row() !== null;
            $check->close();
            if ($there === true) {
                continue;
            }
            $cols = array_keys($row);
            $ins  = Brs::$writer->prepare(
                'INSERT INTO `' . $table . '` (`' . implode('`, `', $cols) . '`) VALUES ('
                . implode(', ', array_fill(0, count($cols), '?')) . ')'
            );
            $values = array_values($row);
            $ins->bind_param(str_repeat('s', count($values)), ...$values);
            $ins->execute();
            $ins->close();
            $put++;
        }
    }

    return $put;
}

/**
 * Every row of the held-back tables, keyed by table and primary key, with the
 * columns the database works out for itself left off so they can be re-inserted.
 *
 * @return array<string, array<string, array<string, mixed>>>
 */
function brs_savedHeldBack(): array
{
    $saved = [];
    foreach (brs_heldBack() as $table) {
        $worked = [];
        $rs = Brs::$reader->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
            . "AND TABLE_NAME = '" . $table . "' AND GENERATION_EXPRESSION IS NOT NULL AND GENERATION_EXPRESSION <> ''"
        );
        while (($row = $rs->fetch_row()) !== null) {
            $worked[(string) $row[0]] = true;
        }
        $rs->free();

        $rows = Brs::$reader->query('SELECT * FROM `' . $table . '`');
        while (($row = $rows->fetch_assoc()) !== null) {
            foreach (array_keys($worked) as $drop) {
                unset($row[$drop]);
            }
            $key = [];
            foreach (brs_primaryKey($table) as $pkCol) {
                $key[] = (string) $row[$pkCol];
            }
            $saved[$table][implode('|', $key)] = $row;
        }
        $rows->free();
    }

    return $saved;
}

/**
 * One table's columns that point at another table.
 *
 * Used to bound `brs_putHeldBackRows()` to rows a CASCADE could really have
 * taken — see its note for why that bound matters.
 *
 * @return list<string>
 */
function brs_foreignKeyColumns(string $table): array
{
    static $seen = [];
    if (isset($seen[$table]) === false) {
        $cols = [];
        $rs = Brs::$reader->query(
            "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() "
            . "AND TABLE_NAME = '" . $table . "' AND REFERENCED_TABLE_NAME IS NOT NULL"
        );
        while (($row = $rs->fetch_row()) !== null) {
            $cols[] = (string) $row[0];
        }
        $rs->free();
        $seen[$table] = array_values(array_unique($cols));
    }

    return $seen[$table];
}

/**
 * One table's primary-key columns, in order.
 *
 * @return list<string>
 */
function brs_primaryKey(string $table): array
{
    static $seen = [];
    if (isset($seen[$table]) === false) {
        $cols = [];
        $rs = Brs::$reader->query(
            "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() "
            . "AND TABLE_NAME = '" . $table . "' AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION"
        );
        while (($row = $rs->fetch_row()) !== null) {
            $cols[] = (string) $row[0];
        }
        $rs->free();
        $seen[$table] = $cols;
    }

    return $seen[$table];
}

/**
 * Empty the holding table, and say how many rows were in it (#694).
 *
 * WHY THIS IS NOT A SILENT SWEEP. Since #694 a restore that holds a table back
 * KEEPS the rows a cascade took out of it, in `tblRestoreHeldRows`, so an
 * administrator can put them back. Every proof that causes that cascade
 * therefore leaves rows behind, and `brs_reset()` compares the WHOLE database —
 * so a proof that breaks the world this way has to mend this too.
 *
 * It returns the COUNT so the caller can CHECK it was not nothing. A proof that
 * called this and ignored the answer would go on passing the day the rescue
 * stopped happening, which is exactly the shape of dead check this project has
 * been caught by before. Proof 27 is the test OF the kept rows; everywhere else
 * this is only a mend.
 */
function brs_clearHeldRows(): int
{
    $writer = Brs::$writer;
    $there  = $writer->query('SHOW TABLES LIKE \'tblRestoreHeldRows\'');
    if ($there === false) {
        return 0;
    }
    $exists = $there->num_rows > 0;
    $there->free();
    if ($exists === false) {
        return 0;
    }
    $writer->query('DELETE FROM tblRestoreHeldRows');

    return (int) $writer->affected_rows;
}

/**
 * The tables an OLD-FORM snapshot cannot put back, READ FROM THE CLASS.
 *
 * `DbBackup::WHOLE_DATABASE_ONLY` is the ONE place that decides which tables a
 * restore refuses to put back without the rest of the database, so this asks it
 * rather than naming them. A list typed into this file would be a second copy
 * of the thing being tested, which is the shape this project has been caught by
 * before — and it would go stale silently the day a fourth table joined.
 *
 * @return list<string>
 */
function brs_heldBack(): array
{
    return array_keys(DbBackup::WHOLE_DATABASE_ONLY);
}

/**
 * The same comparison, with the tables an OLD-FORM snapshot cannot put back
 * left out — and nothing else.
 *
 * WHY THIS EXISTS, because it is a real limit of the old form and not a
 * convenience. A snapshot written before 27 October 2026 does not say that it
 * covers the whole database, so `restoreAll()` deliberately HOLDS BACK
 * `tblMigrations`, `tblSettings` and `tblTotpBackupCodes` — each records what
 * has already happened, and putting one back without the rest loses data. The
 * restore says so in a warning, in those words.
 *
 * `brs_heldBack()` reads the WHOLE list, which has four names on it since #697.
 * Only three can ever be held back from a snapshot in this form, because the
 * fourth (`tblRestoreHeldRows`) did not exist when a snapshot in this form could
 * still be written — so one name is excluded from the comparison for nothing.
 * That is harmless and deliberate: the list is read from the class rather than
 * typed, and the proofs that care about the holding table clear it and CHECK the
 * count separately rather than relying on this comparison.
 *
 * On top of that, restoring a table those three are LINKED to can change them
 * anyway: `tblSettings.siteID` carries `ON DELETE CASCADE` from `tblSites`, so
 * replacing the sites takes any per-organisation setting row with it, and
 * nothing puts it back because that table is held back. `restoreAll()` warns
 * about this too, naming the table.
 *
 * SO WHY DID THIS ONLY START FAILING NOW? Because until migration 231 (#677)
 * there had never BEEN a per-organisation settings row: every seeded row has
 * `siteID` empty, the cascade had nothing to take, and "every value of every
 * table is as it was" happened to be true. #677 copied each organisation's
 * address down into its own row, and the first such row made a
 * previously-true expectation false. The behaviour it describes is older than
 * the expectation.
 *
 * Measured on 31 October 2026: one row (`org.address.countryCode`, siteID 1)
 * disappears, and `restoreAll()` reports both reasons in its `warnings`. Since
 * #942 a fresh install holds no such row (the country is seeded empty, so
 * migration 231 copies nothing down), so proofs 6 and 17 each add a
 * per-organisation row of their own for the cascade to take.
 *
 * @param list<string> $cannot The tables the old form cannot put back.
 */
function brs_checkSameExcept(array $expected, array $cannot, string $what): bool
{
    $differ = brs_differences(
        array_diff_key($expected, array_flip($cannot)),
        brs_fingerprint($cannot)
    );
    return brs_check($differ === '', $what, 'these tables differ: ' . $differ);
}

/**
 * Call a method the class may not have, without stopping the proof. A release
 * older than this test has no newestFinished() or unfinishedCount(); run
 * against one, the check fails and says so, and the checks after it (which
 * are about what that release DOES do) still run.
 */
function brs_ask(DbBackup $backup, string $method): mixed
{
    return method_exists($backup, $method) === true ? $backup->$method() : 'this release has no ' . $method . '()';
}

/** A result from the class, shortened for a failure message. */
function brs_say(mixed $result): string
{
    return substr((string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 0, 600);
}

// =============================================================================
// 🧱 The test's own rows
// =============================================================================

function brs_sql(string ...$statements): void
{
    foreach ($statements as $statement) {
        Brs::$writer->query($statement);
    }
}

/** Imported calendar events: raw bytes that are not text, a zero byte in the middle, zero bytes at the end. */
function brs_addByteRows(): void
{
    brs_sql(
        "INSERT INTO tblExternalFeeds (feedID, siteID, name, url) VALUES (970701, 1, 'Self-test calendar', 'https://calendar.example.com/self-test.ics')",
        // Each event names its zone: since #604 the column has no default, and
        // the database refuses an event with none. 'UTC' is a test value.
        "INSERT INTO tblEvents (eventID, siteID, eventName, eventSlug, startDateTime, timezone, externalFeedID, externalUidHash) VALUES "
        . "(970501, 1, 'Ordinary event — côté jardin 🍂', 'brs-ordinary', '2026-10-25 01:30:00', 'UTC', NULL, NULL), "
        . "(970502, 1, 'Imported event', 'brs-imported', '2026-11-01 10:00:00', 'UTC', 970701, UNHEX(SHA2('uid-1@example.com', 256))), "
        . "(970503, 1, 'Imported, awkward bytes', 'brs-awkward', '2026-11-02 10:00:00', 'UTC', 970701, UNHEX('FF00FE80C328A0A1E28200000A0D22275C7B7D5B5D2C3A00000000000000FF00')), "
        . "(970504, 1, 'Imported, ends in zero bytes', 'brs-zeros', '2026-11-03 10:00:00', 'UTC', 970701, UNHEX('4142000000000000000000000000000000000000000000000000000000000000'))",
        "INSERT INTO tblExternalEventChoices (choiceID, siteID, feedID, scope, externalUidHash, audienceLevel, createdAt) VALUES "
        . "(970801, 1, 970701, 'series', UNHEX(SHA2('uid-1@example.com', 256)), 'members', '2026-10-01 09:00:00')"
    );
}

/**
 * Every table whose rows can point at rows of the same table, each with an
 * OLDER row pointing at a NEWER one (the order that could never be restored);
 * plus, in tblTasks, a ring of two rows and a row pointing at itself.
 */
function brs_addSelfPointingRows(): void
{
    brs_sql(
        // 🕰️ The zone is named because tblVenues.timezone has no default since #782 (migration 273).
        "INSERT INTO tblVenues (venueID, venueName, countryCode, timezone) VALUES (" . BRS_VENUE . ", 'Self-test hall', 'GB', 'Europe/London')",
        "INSERT INTO tblVenueAgreements (agreementID, siteID, venueID, title, status, `currency`) VALUES (970001, 1, " . BRS_VENUE . ", 'Hall hire 2025', 'active', 'EUR'), (970002, 1, " . BRS_VENUE . ", 'Hall hire 2026', 'active', 'EUR')",
        "UPDATE tblVenueAgreements SET status = 'superseded', supersededByID = 970002 WHERE agreementID = 970001",
        "INSERT INTO tblTasks (taskID, siteID, title) VALUES (970001, 1, 'Older task'), (970002, 1, 'Newer task'), (970003, 1, 'Ring A'), (970004, 1, 'Ring B'), (970005, 1, 'Points at itself')",
        "UPDATE tblTasks SET parentTaskID = 970002 WHERE taskID = 970001",
        "UPDATE tblTasks SET parentTaskID = 970004 WHERE taskID = 970003",
        "UPDATE tblTasks SET parentTaskID = 970003 WHERE taskID = 970004",
        "UPDATE tblTasks SET parentTaskID = 970005 WHERE taskID = 970005",
        "INSERT INTO tblEventCategories (categoryID, categoryName, categorySlug) VALUES (970001, 'Older category', 'brs-older-cat'), (970002, 'Newer category', 'brs-newer-cat')",
        "UPDATE tblEventCategories SET parentID = 970002 WHERE categoryID = 970001",
        "INSERT INTO tblEventSeries (seriesID, seriesName, seriesSlug) VALUES (970001, 'Older series', 'brs-older-series'), (970002, 'Newer series', 'brs-newer-series')",
        "UPDATE tblEventSeries SET parentID = 970002 WHERE seriesID = 970001",
        "INSERT INTO tblEventTypes (typeID, typeName, typeSlug) VALUES (970001, 'Older type', 'brs-older-type'), (970002, 'Newer type', 'brs-newer-type')",
        "UPDATE tblEventTypes SET parentID = 970002 WHERE typeID = 970001",
        "INSERT INTO tblAttendanceServiceTypes (serviceTypeID, typeName, typeSlug) VALUES (970001, 'Older service', 'brs-older-service'), (970002, 'Newer service', 'brs-newer-service')",
        "UPDATE tblAttendanceServiceTypes SET parentID = 970002 WHERE serviceTypeID = 970001",
        "INSERT INTO tblAssetLocations (locationID, locationName) VALUES (970001, 'Older location'), (970002, 'Newer location')",
        "UPDATE tblAssetLocations SET parentLocationID = 970002 WHERE locationID = 970001",
        "INSERT INTO tblAssets (assetID, name, publicToken, `currency`) VALUES (970001, 'Older asset', REPEAT('y', 32), 'EUR'), (970002, 'Newer asset', REPEAT('z', 32), 'EUR')",
        "UPDATE tblAssets SET parentAssetID = 970002 WHERE assetID = 970001",
        "INSERT INTO tblAssetLoans (loanID, assetID, direction, counterpartyType) VALUES (970001, 970001, 'out', 'other'), (970002, 970001, 'out', 'other')",
        "UPDATE tblAssetLoans SET parentLoanID = 970002 WHERE loanID = 970001"
    );
}

/** Which of the nine self-pointing tables the rows above cover, read from the database so a tenth cannot go unnoticed. */
function brs_selfPointingTables(): array
{
    $tables = [];
    $rs = Brs::$reader->query(
        'SELECT DISTINCT TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE '
        . 'WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = TABLE_NAME ORDER BY 1'
    );
    while (($row = $rs->fetch_row()) !== null) {
        $tables[] = (string) $row[0];
    }
    return $tables;
}

/** Damage the self-pointing rows in ways a restore must undo: a pointer emptied, a row deleted, a row changed, a row added. */
function brs_damageSelfPointingRows(): void
{
    brs_sql(
        'UPDATE tblVenueAgreements SET supersededByID = NULL WHERE agreementID = 970001',
        "UPDATE tblVenueAgreements SET title = 'Changed after the snapshot' WHERE agreementID = 970002",
        'UPDATE tblTasks SET parentTaskID = NULL WHERE taskID IN (970003, 970005)',
        'DELETE FROM tblTasks WHERE taskID = 970001',
        "INSERT INTO tblTasks (taskID, siteID, title) VALUES (970099, 1, 'Added after the snapshot')",
        'UPDATE tblEventSeries SET parentID = NULL WHERE seriesID = 970001',
        'UPDATE tblAssets SET parentAssetID = NULL WHERE assetID = 970001'
    );
}

/** The large table: plain, repeatable rows, so reloading them gives exactly the same table. */
function brs_loadBigRows(): void
{
    $padding = str_repeat('activity log padding ', 10);
    for ($from = 0; $from < Brs::$bigRows; $from += 1000) {
        $values = [];
        for ($i = $from; $i < min(Brs::$bigRows, $from + 1000); $i++) {
            $values[] = '(' . (BRS_BIG_ID + $i) . ", NULL, NULL, 'SelfTestRow', 'Row " . $i . ' ' . $padding
                      . "', '{}', 'session-" . $i . "', '192.0.2.1', 'backup self-test', '{}', '2026-01-01 00:00:00')";
        }
        Brs::$writer->query(
            'INSERT INTO tblActivityLogs (logID, siteID, userID, activityType, activityDescription, requestHeaders, '
            . 'sessionID, visitorIP, userAgent, sessionDataSnapshot, `timestamp`) VALUES ' . implode(',', $values)
        );
    }
}

function brs_bigRowCount(mysqli $db): int
{
    return (int) $db->query('SELECT COUNT(*) FROM tblActivityLogs WHERE logID >= ' . BRS_BIG_ID)->fetch_row()[0];
}

/**
 * The link from an attendance session to its event (`fk_att_sess_event`), put
 * in place or taken away. Proof 16 needs to take a snapshot BEFORE that link
 * exists and restore it AFTER.
 *
 * The link is added by migration 210 (roll-out package E), written here the
 * way that migration writes it. A database built before that migration does
 * not have it and one built after does, so this works from either: it looks
 * first, and brs_reset() puts back whichever was there at the start.
 */
function brs_sessionLink(?bool $wanted = null): bool
{
    $present = (int) Brs::$writer->query(
        "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() "
        . "AND TABLE_NAME = 'tblAttendanceSessions' AND CONSTRAINT_NAME = 'fk_att_sess_event'"
    )->fetch_row()[0] === 1;
    if ($wanted === true && $present === false) {
        Brs::$writer->query('ALTER TABLE `tblAttendanceSessions` ADD CONSTRAINT `fk_att_sess_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE SET NULL');
    } elseif ($wanted === false && $present === true) {
        Brs::$writer->query('ALTER TABLE `tblAttendanceSessions` DROP FOREIGN KEY `fk_att_sess_event`');
    }
    return $present;
}

/**
 * Remove every row and scratch table this test makes. With $keepBigRows the
 * large table's rows are left in place (reloaded if any are missing), so the
 * four proofs that need them do not each load 60,000 rows again.
 *
 * The rows are deleted with the database's link checking switched off ON THE
 * TEST'S OWN CONNECTION ONLY, so the order does not matter. The class under
 * test never runs on this connection and never has that checking off.
 */
function brs_tidy(bool $keepBigRows = false): void
{
    $writer = Brs::$writer;
    brs_unhideHeldRows();
    $writer->query('SET SESSION foreign_key_checks = 0');
    foreach (BRS_FIXTURE_TABLES as $table => $column) {
        $writer->query('DELETE FROM `' . $table . '` WHERE `' . $column . '` >= ' . BRS_ID
                     . ($table === 'tblActivityLogs' && $keepBigRows === true ? ' AND `' . $column . '` < ' . BRS_BIG_ID : ''));
    }
    foreach (BRS_SCRATCH_TABLES as $table) {
        $writer->query('DROP TABLE IF EXISTS `' . $table . '`');
    }
    if ($keepBigRows === true && brs_bigRowCount($writer) !== Brs::$bigRows) {
        $writer->query('DELETE FROM tblActivityLogs WHERE logID >= ' . BRS_BIG_ID);
        brs_loadBigRows();
    }
    $writer->query('SET SESSION foreign_key_checks = 1');
}

/**
 * Put the database back to its starting state, and CHECK that it is.
 */
function brs_reset(bool $withBigRows): void
{
    brs_tidy($withBigRows);
    brs_sessionLink(Brs::$sessionLinkAtStart);
    // 🔗 NO MEND HERE, ON PURPOSE. Restoring a table that a HELD-BACK table
    //    points at cascades its children away — `tblSettings.siteID` from
    //    `tblSites` is the live case — and nothing puts them back, because that
    //    table is held back deliberately. The two proofs that cause it
    //    (6 and 17) mend it themselves, at the point of breakage, and proof 6
    //    checks that it really had something to mend.
    //
    //    A catch-all here was tried and REMOVED: with those two in place,
    //    deleting it failed not one of the 364 checks. An unexercised guard is
    //    worse than none, because it is believed. If a new proof ever breaks the
    //    world this way, it mends it where it breaks it.

    $now = brs_fingerprint();
    if ($withBigRows === true && Brs::$baseBig === null) {
        // First time the large table is loaded: everything else must still be
        // the starting state.
        $expected = Brs::$base;
        $expected['tblActivityLogs'] = $now['tblActivityLogs'] ?? '';
        Brs::$baseBig = $expected;
    }
    $differ = brs_differences($withBigRows === true ? Brs::$baseBig : Brs::$base, $now);
    if ($differ !== '') {
        echo "\nSTOPPED. The database could not be put back to its starting state, so nothing after this\n";
        echo "point would mean anything. These tables differ: " . $differ . "\n";
        echo "Rebuild the database from web/_sql/full_schema.sql and run again.\n";
        exit(2);
    }
}

// =============================================================================
// 📁 Snapshot folders: the test's own reading and editing of them
// =============================================================================

/** The file a snapshot keeps one table in: the new form's or the old form's, whichever is there. */
function brs_tableFile(string $dir, string $table): string
{
    return is_file($dir . '/' . $table . '.jsonl') === true ? $dir . '/' . $table . '.jsonl' : $dir . '/' . $table . '.json';
}

function brs_copyFolder(string $from, string $to): void
{
    mkdir($to, 0750, true);
    foreach (scandir($from) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            copy($from . '/' . $entry, $to . '/' . $entry);
        }
    }
}

function brs_removeFolder(string $dir): void
{
    // Only ever a folder this run made, under its own scratch root.
    if ($dir === '' || Brs::$root === '' || str_starts_with($dir, Brs::$root) === false || is_dir($dir) === false) {
        return;
    }
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path) === true && is_link($path) === false) {
            brs_removeFolder($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
}

/** Change a snapshot's manifest: one table's checksum and row count, after the test has edited that table's file. */
function brs_remanifest(string $dir, string $table, ?string $sha256, ?int $rows = null): void
{
    $manifest = json_decode((string) file_get_contents($dir . '/_manifest.json'), true);
    if ($sha256 !== null) {
        $manifest['tables'][$table]['sha256'] = $sha256;
    }
    if ($rows !== null) {
        $manifest['tables'][$table]['rows'] = $rows;
    }
    file_put_contents($dir . '/_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/**
 * A copy of a good snapshot holding ONE row the database must refuse: a venue
 * agreement for a venue that does not exist. Its checksum is made to match, so
 * only actually writing the row can find the fault.
 */
function brs_plantBadRow(string $good, string $bad): bool
{
    brs_copyFolder($good, $bad);
    $file   = brs_tableFile($bad, 'tblVenueAgreements');
    $edited = str_replace('"' . BRS_VENUE . '"', '"' . BRS_NO_SUCH_VENUE . '"', (string) file_get_contents($file), $changed);
    file_put_contents($file, $edited);
    brs_remanifest($bad, 'tblVenueAgreements', hash('sha256', $edited));
    return $changed > 0;
}

// =============================================================================
// 👶 Child processes (for limits, and for things that get killed)
// =============================================================================

/**
 * Start this script again as a separate process doing one job with the class.
 * It prints "THREAD <its database connection's number>" and later
 * "RESULT <json>". A separate process is the only way to give the class a
 * memory limit of its own, or to kill it half way.
 *
 * @return array{process: resource, out: resource, err: resource}
 */
function brs_startChild(string $job, array $arguments, array $phpOptions = []): array
{
    $command = array_merge([PHP_BINARY], $phpOptions, [__FILE__, '--child=' . $job], $arguments);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($process) === false) {
        throw new RuntimeException('Could not start a child process.');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    return ['process' => $process, 'out' => $pipes[1], 'err' => $pipes[2], 'seen' => '', 'errors' => ''];
}

/** Read whatever the child has printed so far. */
function brs_readChild(array &$child): void
{
    $child['seen']   .= (string) stream_get_contents($child['out']);
    $child['errors'] .= (string) stream_get_contents($child['err']);
}

function brs_childRunning(array &$child): bool
{
    brs_readChild($child);
    return proc_get_status($child['process'])['running'] === true;
}

/** Wait for the child to end (or stop it after the deadline); returns its RESULT, or null if it never gave one. */
function brs_finishChild(array &$child, int $deadlineSeconds = 900): ?array
{
    $until = microtime(true) + $deadlineSeconds;
    while (brs_childRunning($child) === true) {
        if (microtime(true) > $until) {
            proc_terminate($child['process'], 9);
            break;
        }
        usleep(20000);
    }
    usleep(20000);
    brs_readChild($child);
    fclose($child['out']);
    fclose($child['err']);
    proc_close($child['process']);
    if (preg_match('/^RESULT (.*)$/m', $child['seen'], $found) === 1) {
        $result = json_decode($found[1], true);
        return is_array($result) === true ? $result : null;
    }
    return null;
}

/** The number of the child's database connection, once it has printed it. */
function brs_childThread(array &$child): int
{
    $until = microtime(true) + 60;
    while (microtime(true) < $until) {
        brs_readChild($child);
        if (preg_match('/^THREAD (\d+)$/m', $child['seen'], $found) === 1) {
            return (int) $found[1];
        }
        usleep(5000);
    }
    return 0;
}

/** Wait until a condition holds; false if the deadline passes first. */
function brs_waitFor(callable $condition, float $seconds): bool
{
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until) {
        if ($condition() === true) {
            return true;
        }
        usleep(2000);
    }
    return false;
}

/**
 * Wait until the DATABASE's clock has moved on to the next second, and say
 * whether it did.
 *
 * A column declared `DEFAULT CURRENT_TIMESTAMP` (or `ON UPDATE
 * CURRENT_TIMESTAMP`) is stamped to the second. If a restore, or a put-back,
 * let the database stamp such a column instead of writing the value it was
 * given, the result would differ from the original ONLY when the two moments
 * fall in different seconds — so a comparison made without this passes or
 * fails on the timing of the run, not on the code (#912). The re-stamped
 * `updatedAt` of #694 was caught every run only because that test row carried
 * a fixed date from long ago; a row stamped by the database when the test
 * wrote it has no such margin. Calling this after taking the "before"
 * picture makes every later stamp land in a later second, so such a fault
 * fails EVERY run. The database's clock is asked rather than PHP's, because it
 * is the database that does the stamping.
 */
function brs_waitForTheNextSecond(): bool
{
    $now   = static fn (): string => (string) Brs::$writer->query('SELECT NOW()')->fetch_row()[0];
    $start = $now();
    return brs_waitFor(static fn (): bool => $now() !== $start, 3.0);
}

/** The snapshot folder a child is writing into, once the large table's file has appeared in it. */
function brs_folderBeingWritten(string $root): string
{
    foreach (glob($root . '/upgrade-*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (is_file($dir . '/_manifest.json') === false
            && (is_file($dir . '/tblActivityLogs.jsonl') === true || is_file($dir . '/tblActivityLogs.json') === true)
        ) {
            return $dir;
        }
    }
    return '';
}

/** What a child process does. Never reached in an ordinary run. */
function brs_runChild(string $job, array $arguments): never
{
    $db = brs_connect();
    echo 'THREAD ' . $db->thread_id . "\n";
    $backup = new DbBackup($db, $arguments[0]);
    $result = match ($job) {
        'snapshot' => $backup->snapshot('self-test child'),
        'check'    => $backup->restoreAll($arguments[0] . '/' . $arguments[1], true),
        'restore'  => $backup->restoreAll($arguments[0] . '/' . $arguments[1], false),
        default    => ['success' => false, 'error' => 'unknown job'],
    };
    $result['peak_mb'] = round(memory_get_peak_usage(true) / 1048576, 1);
    echo 'RESULT ' . json_encode($result, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    exit(0);
}

// =============================================================================
// 🧊 The OLD form, written by a frozen copy of the old writer
// =============================================================================

/**
 * Write a snapshot exactly as DbBackup did before October 2026: one
 * pretty-printed JSON document per table and a manifest with no `format`.
 *
 * FROZEN ON PURPOSE. This is a copy of the old writer's logic and must not be
 * "tidied" to match the class: its whole job is to keep producing the files
 * that real customers have on disk, so proof 6 can show they still restore.
 *
 * ⚠️ IT LEAVES OUT `tblRestoreHeldRows`, AND THAT IS NOT A CONVENIENCE — IT IS
 *    WHAT MAKES THE FIXTURE REAL. A snapshot in this form has no
 *    `whole_database` flag, so it was written before that flag existed
 *    (27 October 2026, commit b7496b7). The holding table did not exist until
 *    migration 233 (31 October 2026, commit ac1b19e). So NO snapshot a customer
 *    can have in this form contains that table.
 *
 *    This function reads every live `tbl%` table, so it HAPPILY produced one
 *    that did — a state production cannot reach. The #697 package then built a
 *    check on it ("the holding table was among the tables left exactly as they
 *    are"), wrote four documents describing a "second effect" that is a no-op
 *    for every real old-form snapshot, and changed a true sentence in the
 *    customer-facing help page ("leaves three tables alone") into a false one.
 *    Found by the independent check, which restored a genuine one and read the
 *    answer. The exact shape the #645 and #694 notes warn about: when a check
 *    exists to prove something ORDINARY still works, check the fixture is
 *    actually ordinary.
 *
 *    The hand-edited case — a MODERN snapshot with the flag taken out, which
 *    does contain the table — is the only one the `WHOLE_DATABASE_ONLY`
 *    addition changes, and section G of proof 28 is where that is exercised.
 */
function brs_legacySnapshot(mysqli $db, string $dir): void
{
    mkdir($dir, 0750, true);
    $generated = [];
    $rs = $db->query(
        'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() '
        . "AND GENERATION_EXPRESSION IS NOT NULL AND GENERATION_EXPRESSION <> ''"
    );
    while (($row = $rs->fetch_assoc()) !== null) {
        $generated[(string) $row['TABLE_NAME']][] = (string) $row['COLUMN_NAME'];
    }
    $manifest = ['created_at' => date('c'), 'reason' => 'old form', 'php_version' => PHP_VERSION,
                 'mysql_server' => $db->server_info, 'tables' => []];
    $tables = $db->query("SHOW TABLES LIKE 'tbl%'");
    while (($listed = $tables->fetch_array(MYSQLI_NUM)) !== null) {
        $table   = (string) $listed[0];
        // See the note above: a real snapshot in this form predates this table.
        if ($table === 'tblRestoreHeldRows') {
            continue;
        }
        $rs      = $db->query('SELECT * FROM `' . $table . '`');
        $columns = [];
        foreach ($rs->fetch_fields() as $field) {
            $columns[] = (string) $field->name;
        }
        $columns = array_values(array_diff($columns, $generated[$table] ?? []));
        $rows    = [];
        while (($row = $rs->fetch_assoc()) !== null) {
            foreach ($generated[$table] ?? [] as $column) {
                unset($row[$column]);
            }
            $rows[] = $row;
        }
        $json = json_encode(
            ['meta' => ['table' => $table, 'columns' => $columns, 'row_count' => count($rows), 'snapped_at' => date('c')], 'rows' => $rows],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        file_put_contents($dir . '/' . $table . '.json', $json);
        $manifest['tables'][$table] = ['columns' => $columns, 'rows' => count($rows), 'sha256' => hash('sha256', $json)];
    }
    file_put_contents($dir . '/_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

// =============================================================================
// 📐 The committed sample files
// =============================================================================

/** The names of the properties in a file's manifest, one table's entry, first line and last line. */
function brs_shapeOf(string $dir, string $table): array
{
    $manifest = json_decode((string) @file_get_contents($dir . '/_manifest.json'), true);
    $lines    = @file($dir . '/' . $table . '.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
    $keys     = static function (mixed $value): array {
        $names = is_array($value) === true ? array_keys($value) : [];
        sort($names);
        return $names;
    };
    return [
        'manifest'   => $keys($manifest),
        'table'      => $keys($manifest['tables'][$table] ?? null),
        'first line' => $keys(json_decode($lines[0] ?? '', true)),
        'last line'  => $keys(json_decode($lines[count($lines) - 1] ?? '', true)),
    ];
}

/** Write the sample that the schema check reads: a real snapshot's manifest, cut down to two small tables, and those two files. */
function brs_writeSamples(string $snapshot): void
{
    $keep     = ['tblExternalEventChoices', 'tblExternalFeeds'];
    $manifest = json_decode((string) file_get_contents($snapshot . '/_manifest.json'), true);
    $manifest['tables'] = array_intersect_key($manifest['tables'], array_flip($keep));
    if (is_dir(BRS_SAMPLE_DIR) === false) {
        mkdir(BRS_SAMPLE_DIR, 0755, true);
    }
    file_put_contents(
        BRS_SAMPLE_DIR . '/_manifest.json',
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
    );
    foreach ($keep as $table) {
        copy($snapshot . '/' . $table . '.jsonl', BRS_SAMPLE_DIR . '/' . $table . '.jsonl');
    }
}

// =============================================================================
// 🧪 The proofs
// =============================================================================

/** 1 — imported calendar events with awkward raw bytes (#577). */
function brs_proof1(): void
{
    brs_addByteRows();
    $before = brs_fingerprint();
    $backup = brs_backup('p1');

    $taken = $backup->snapshot('proof 1');
    if (brs_check($taken['success'] === true, 'a snapshot is taken with imported calendar events in the database', brs_say($taken)) === false) {
        return;
    }
    $head = json_decode((string) (@file($taken['directory'] . '/tblEvents.jsonl')[0] ?? ''), true);
    brs_check(
        is_array($head) === true && in_array('externalUidHash', (array) ($head['base64'] ?? []), true) === true,
        'the events file says its raw-bytes column travels as base64',
        'first line: ' . brs_say($head)
    );
    if (is_dir(BRS_SAMPLE_DIR) === true) {
        $now    = brs_shapeOf($taken['directory'], 'tblExternalEventChoices');
        $sample = brs_shapeOf(BRS_SAMPLE_DIR, 'tblExternalEventChoices');
        brs_check(
            $now === $sample,
            'the committed sample files still have the shape the class writes today',
            "written today: " . brs_say($now) . "\ncommitted sample: " . brs_say($sample)
            . "\nRun this script with --write-samples, and bring the two schema files into line."
        );
    } else {
        brs_check(false, 'the committed sample files are present', BRS_SAMPLE_DIR . ' is missing');
    }

    brs_sql(
        'UPDATE tblEvents SET externalUidHash = UNHEX(REPEAT(\'11\', 32)) WHERE eventID = 970503',
        'DELETE FROM tblExternalEventChoices WHERE choiceID = 970801',
        'DELETE FROM tblEvents WHERE eventID = 970504',
        "INSERT INTO tblEvents (eventID, siteID, eventName, eventSlug, startDateTime, timezone) VALUES (970599, 1, 'Added after the snapshot', 'brs-added', '2026-12-01 10:00:00', 'UTC')"
    );
    brs_check(brs_differences($before, brs_fingerprint()) !== '', 'the damage really changed the database');

    $restored = $backup->restoreAll($taken['directory']);
    brs_check($restored['success'] === true, 'the snapshot is put back', brs_say($restored));
    brs_checkSame($before, 'every value of every table is as it was, raw bytes included');
}

/** 2 — rows that point at rows of their own table (#578). */
function brs_proof2(): void
{
    brs_addSelfPointingRows();
    $covered = array_intersect(brs_selfPointingTables(), array_keys(BRS_FIXTURE_TABLES));
    brs_check(
        count($covered) === count(brs_selfPointingTables()) && count($covered) >= 9,
        'this proof has rows in every table that points at itself (' . count(brs_selfPointingTables()) . ' today)',
        'not covered: ' . implode(', ', array_diff(brs_selfPointingTables(), array_keys(BRS_FIXTURE_TABLES)))
    );
    $before = brs_fingerprint();
    $backup = brs_backup('p2');

    $taken = $backup->snapshot('proof 2');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    brs_damageSelfPointingRows();
    brs_check(brs_differences($before, brs_fingerprint()) !== '', 'the damage really changed the database');

    $restored = $backup->restoreAll($taken['directory']);
    brs_check($restored['success'] === true, 'the snapshot is put back although older rows point at newer ones', brs_say($restored));
    brs_checkSame($before, 'every value of every table is as it was: chains, the ring and the row pointing at itself');
}

/** 3 — the same, with "last changed" dates that filling a pointer in must not re-stamp. */
function brs_proof3(): void
{
    brs_addSelfPointingRows();
    $stamped = [];
    $rs = Brs::$reader->query(
        "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND EXTRA LIKE '%on update%'"
    );
    while (($row = $rs->fetch_row()) !== null) {
        if (in_array($row[0], brs_selfPointingTables(), true) === true) {
            $stamped[(string) $row[0]] = (string) $row[1];
            // Setting the column by name is what stops the database stamping it with "now".
            Brs::$writer->query('UPDATE `' . $row[0] . '` SET `' . $row[1] . "` = '2020-01-02 03:04:05' WHERE `"
                              . BRS_FIXTURE_TABLES[$row[0]] . '` >= ' . BRS_ID);
        }
    }
    brs_check(count($stamped) >= 5, 'at least five self-pointing tables have a date the database re-stamps on change (' . count($stamped) . ')');
    $before = brs_fingerprint();
    $backup = brs_backup('p3');

    $taken = $backup->snapshot('proof 3');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    brs_damageSelfPointingRows();
    $restored = $backup->restoreAll($taken['directory']);
    brs_check($restored['success'] === true, 'the snapshot is put back', brs_say($restored));

    $task = (string) (Brs::$reader->query('SELECT updatedAt FROM tblTasks WHERE taskID = 970001')->fetch_row()[0] ?? 'row missing');
    brs_check($task === '2020-01-02 03:04:05', 'a task whose pointer was filled in still carries its old "last changed" date', 'it now reads ' . $task);
    brs_checkSame($before, 'every value of every table is as it was');
}

/** 4 — the rehearsal gives the restore's own answer and changes nothing. */
function brs_proof4(): void
{
    brs_addSelfPointingRows();
    $before = brs_fingerprint();
    $backup = brs_backup('p4');

    $taken = $backup->snapshot('proof 4');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    $bad = dirname($taken['directory']) . '/planted-bad-row';
    brs_check(brs_plantBadRow($taken['directory'], $bad) === true, 'a row the database must refuse was planted in a copy of the snapshot (checksum made to match)');

    brs_damageSelfPointingRows();
    $damaged = brs_fingerprint();

    $rehearsal = $backup->restoreAll($bad, true);
    brs_check($rehearsal['success'] === false, 'the check-only run says NO to the snapshot holding the bad row', brs_say($rehearsal));
    brs_check(
        str_contains((string) $rehearsal['error'], 'tblVenueAgreements') === true
        && str_contains((string) $rehearsal['error'], 'venueID') === true
        && str_contains((string) $rehearsal['error'], BRS_NO_SUCH_VENUE) === true,
        'and says why: it names the table, the column and the row that is missing',
        (string) $rehearsal['error']
    );
    brs_checkSame($damaged, 'the database is exactly as it was after that check');

    $real = $backup->restoreAll($bad, false);
    brs_check($real['success'] === false, 'the real restore refuses the same snapshot', brs_say($real));
    brs_checkSame($damaged, 'the database is exactly as it was after the refused restore');

    $rehearsal = $backup->restoreAll($taken['directory'], true);
    brs_check($rehearsal['success'] === true, 'the check-only run says YES to the good snapshot', brs_say($rehearsal));
    brs_check(
        $rehearsal['rows_restored'] === $taken['rows'],
        'and reports having written every row (' . $taken['rows'] . ')',
        brs_say($rehearsal)
    );
    brs_checkSame($damaged, 'THE REHEARSAL CHANGED NOTHING: the database is still exactly in its damaged state');

    $real = $backup->restoreAll($taken['directory'], false);
    brs_check($real['success'] === true, 'the real restore of the good snapshot succeeds', brs_say($real));
    brs_checkSame($before, 'every value of every table is as it was');
}

/** 5 — a large table under a fixed memory limit (#579). */
function brs_proof5(): void
{
    brs_addSelfPointingRows();
    $before = brs_fingerprint();
    $root   = Brs::$root . '/p5';
    mkdir($root, 0750, true);
    $limit  = ['-d', 'memory_limit=' . Brs::$memory];
    $said   = static function (array $child, ?array $result): string {
        return $result === null ? 'the process gave no result. It printed: ' . substr(trim($child['errors'] . $child['seen']), 0, 400) : brs_say($result);
    };

    $child = brs_startChild('snapshot', [$root], $limit);
    $taken = brs_finishChild($child);
    if (brs_check(
        ($taken['success'] ?? false) === true,
        'a snapshot of ' . number_format(Brs::$bigRows) . ' activity-log rows is taken under memory_limit=' . Brs::$memory
        . ' (peak ' . ($taken['peak_mb'] ?? '?') . ' MB)',
        $said($child, $taken)
    ) === false) {
        return;
    }
    $name = basename((string) $taken['directory']);

    brs_damageSelfPointingRows();
    Brs::$writer->query('DELETE FROM tblActivityLogs WHERE logID BETWEEN ' . (BRS_BIG_ID + 10000) . ' AND ' . (BRS_BIG_ID + 10999));
    $damaged = brs_fingerprint();

    $child     = brs_startChild('check', [$root, $name], $limit);
    $rehearsal = brs_finishChild($child);
    brs_check(
        ($rehearsal['success'] ?? false) === true,
        'the rehearsal runs under the same limit (peak ' . ($rehearsal['peak_mb'] ?? '?') . ' MB)',
        $said($child, $rehearsal)
    );
    brs_checkSame($damaged, 'the rehearsal changed nothing');

    $child    = brs_startChild('restore', [$root, $name], $limit);
    $restored = brs_finishChild($child);
    brs_check(
        ($restored['success'] ?? false) === true,
        'the restore runs under the same limit (peak ' . ($restored['peak_mb'] ?? '?') . ' MB)',
        $said($child, $restored)
    );
    brs_checkSame($before, 'every value of every table is as it was, all ' . number_format(Brs::$bigRows) . ' rows included');
}

/** 6 — a snapshot in the old form still restores. */
function brs_proof6(): void
{
    brs_addSelfPointingRows();
    // 🏠 A per-ORGANISATION settings row of this proof's own, so the old-form
    //    restore's `tblSites` cascade has something to take and #694's rescue
    //    something to keep. This proof used to lean on the install script: until
    //    #942 it seeded the installation's country as 'GB', and migration 231
    //    copied that down into organisation 1's own row. Since #942 (D-133) the
    //    country is seeded EMPTY, the copy-down copies nothing, a fresh database
    //    holds no per-organisation settings row at all, and every #694 check
    //    below went red with the rescue working perfectly. A test's premise
    //    must not be a seed value somebody may rightly change. Its number is in
    //    the fixture range, so brs_tidy() removes it between proofs.
    brs_sql("INSERT INTO tblSettings (settingID, siteID, settingKey, settingValue, defaultValue, isSensitive, updatedAt) "
          . "VALUES (970011, 1, 'org.address.countryCode', 'FR', '', 0, '2026-01-02 00:00:00')");
    $before = brs_fingerprint();
    // Kept so this proof can mend the world it is about to break: see
    // brs_putHeldBackRows() for why that is this proof's job.
    $heldBackWas = brs_savedHeldBack();
    $backup = brs_backup('p6');
    $old    = Brs::$root . '/p6/upgrade-20260901-120000';
    brs_legacySnapshot(brs_connect(), $old);
    brs_check(
        is_file($old . '/tblTasks.json') === true && isset(json_decode((string) file_get_contents($old . '/_manifest.json'), true)['format']) === false,
        'an old-form snapshot was written by the frozen copy of the old writer (one .json per table, no "format" in the manifest)'
    );

    brs_damageSelfPointingRows();
    $damaged = brs_fingerprint();

    $rehearsal = $backup->restoreAll($old, true);
    brs_check($rehearsal['success'] === true, 'the rehearsal accepts it', brs_say($rehearsal));
    brs_checkSame($damaged, 'the rehearsal changed nothing');

    $restored = $backup->restoreAll($old, false);
    brs_check($restored['success'] === true, 'the old-form snapshot is put back, self-pointing rows included', brs_say($restored));
    // 🧹 Since #694 the restore KEEPS the rows the cascade took, so this proof
    //    now leaves rows in the holding table and has to clear them. The count
    //    is checked rather than swept, so this cannot quietly become a no-op.
    //    Proof 27 is the test of the kept rows; here it is only a mend.
    $kept = brs_clearHeldRows();
    brs_check($kept > 0, 'the restore KEPT the rows the cascade took out of a held-back table instead of losing them (#694): ' . $kept, 'nothing was kept, so #694 has stopped working');
    // 🧱 The tables the old form HOLDS BACK are left out of this
    //    comparison, and `brs_checkSameExcept()` says at length why. They are
    //    not ignored: the two checks below prove the restore SAID it held them
    //    back, which is the part that matters to somebody putting a real
    //    snapshot back.
    brs_checkSameExcept($before, brs_heldBack(), 'every value of every other table is as it was');
    $saidHeldBack = implode(' ', (array) ($restored['warnings'] ?? []));
    brs_check(
        stripos($saidHeldBack, 'does not say that it covers the whole database') !== false
        && stripos($saidHeldBack, 'tblSettings') !== false,
        'and it SAYS it held those three back, naming them',
        $saidHeldBack
    );
    // 🔗 And it says that restoring a linked table changed one of them anyway:
    //    `tblSettings.siteID` cascades from `tblSites`, so replacing the sites
    //    takes a per-organisation setting row with it and nothing puts it back.
    //    This is the check that would notice the warning being dropped.
    //    TWO SENTENCES, BOTH PINNED. The older one counts the tables outside
    //    the snapshot that changed and by how many rows; it covers EVERY such
    //    table, the ones #694 cannot rescue included. The newer one (#694) says
    //    what the rows WERE and where they are being kept, for the two tables
    //    on DbBackup::CASCADE_RESCUE. #694 ADDED the second; it did not replace
    //    the first, and a draft of the class's own comment claimed it had.
    //    Pinning only one of them would pass with the other deleted.
    brs_check(
        stripos($saidHeldBack, 'NOT in this snapshot were changed as well') !== false,
        'and it warns that linked tables outside the snapshot were changed too, with a count per table (the older, wider sentence)',
        $saidHeldBack
    );
    brs_check(
        stripos($saidHeldBack, 'removed by the database\'s own rule for the link between tblSettings and tblSites') !== false
        && stripos($saidHeldBack, 'being kept for you on the Backup page') !== false
        // 🔢 Matched WITHOUT the pronoun. The sentence agrees with the count now,
        //    so it is "Nothing removes IT on a timer" for one row and "...THEM..."
        //    for several. A pin on one form goes red the day a test world has a
        //    different number of rows in it — which is exactly what happened to
        //    proof 6, whose world holds exactly one per-organisation setting.
        && stripos($saidHeldBack, 'Nothing removes') !== false
        && stripos($saidHeldBack, 'on a timer') !== false,
        'and it ALSO names the rows, the link that took them and where they are being kept (#694)',
        $saidHeldBack
    );

    // A newer form than this release knows must be refused, not guessed at.
    $newer = Brs::$root . '/p6/from-a-newer-release';
    brs_copyFolder($old, $newer);
    $manifest = json_decode((string) file_get_contents($newer . '/_manifest.json'), true);
    $manifest['format'] = 3;
    file_put_contents($newer . '/_manifest.json', json_encode($manifest));
    $refused = $backup->restoreAll($newer, false);
    brs_check(
        $refused['success'] === false && stripos((string) $refused['error'], 'newer release') !== false,
        'a snapshot marked as a newer form than this release knows is refused',
        brs_say($refused)
    );
    brs_check(brs_clearHeldRows() === 0, 'and a REFUSED restore kept nothing: a restore that changes nothing must not leave rows behind either');
    brs_checkSameExcept($before, brs_heldBack(), 'and nothing changed');

    // 🩹 Mend what the old form could not put back, so every later proof still
    //    compares against the world as it really started. The count is checked
    //    rather than assumed: if this ever puts back nothing, the cascade this
    //    proof demonstrates has stopped happening and the two warning checks
    //    above have become decorative.
    $putBack = brs_putHeldBackRows($heldBackWas);
    brs_check(
        $putBack > 0,
        'the rows the cascade took out of a held-back table are put back, so later proofs still mean something ('
        . $putBack . ')',
        'nothing needed putting back, so this proof no longer demonstrates what it says it does'
    );
    brs_checkSame($before, 'and the whole database is back to how this proof found it');
}

/** 7 — a snapshot that fails or is killed is never counted as a backup. */
function brs_proof7(): void
{
    $before = brs_fingerprint();
    $root   = Brs::$root . '/p7';
    $backup = brs_backup('p7');

    $good = $backup->snapshot('proof 7, the good one');
    if (brs_check($good['success'] === true, 'a good snapshot is taken first', brs_say($good)) === false) {
        return;
    }
    $goodName = basename($good['directory']);
    // The folder is named by the second; make sure the next one gets a new name.
    brs_waitFor(static fn (): bool => date('Ymd-His') !== substr($goodName, 8), 3);

    // --- 7a. A failure PHP can catch: the database connection is cut half way.
    $child  = brs_startChild('snapshot', [$root]);
    $thread = brs_childThread($child);
    $seen   = brs_waitFor(static fn (): bool => brs_folderBeingWritten($root) !== '', 120);
    if ($seen === true && $thread > 0) {
        try {
            Brs::$writer->query('KILL ' . $thread);
        } catch (Throwable $e) {
            unset($e);
        }
    }
    $result = brs_finishChild($child);
    brs_check($seen === true, 'a second snapshot was caught half way and its database connection was cut');
    brs_check(
        is_array($result) === true && $result['success'] === false,
        'that snapshot reports failure',
        $result === null ? 'no result. It printed: ' . substr($child['errors'] . $child['seen'], 0, 300) : brs_say($result)
    );
    $folders = array_map('basename', glob($root . '/*', GLOB_ONLYDIR) ?: []);
    brs_check($folders === [$goodName], 'and removed its own unfinished folder', 'folders now: ' . implode(', ', $folders));

    // --- 7b. A failure PHP cannot catch: the whole process is killed.
    brs_waitFor(static fn (): bool => is_dir($root . '/upgrade-' . date('Ymd-His')) === false, 3);
    $child = brs_startChild('snapshot', [$root]);
    $seen  = brs_waitFor(static fn (): bool => brs_folderBeingWritten($root) !== '', 120);
    $left  = brs_folderBeingWritten($root);
    proc_terminate($child['process'], 9);
    $result = brs_finishChild($child);
    brs_check($seen === true && $result === null, 'a third snapshot was killed half way (the process, not just its connection)');
    brs_check(
        $left !== '' && is_dir($left) === true && is_file($left . '/_manifest.json') === false,
        'it left a folder behind with no manifest'
    );

    $list = [];
    foreach ($backup->listSnapshots() as $entry) {
        $list[$entry['name']] = $entry['complete'] ?? 'no "complete" in the list';
    }
    brs_check(($list[basename($left)] ?? null) === false, 'the list marks that folder as unfinished', brs_say($list));
    brs_check(($list[$goodName] ?? null) === true, 'and the good snapshot as finished', brs_say($list));
    brs_check(
        (brs_ask($backup, 'newestFinished')['name'] ?? '') === $goodName,
        'the newest FINISHED snapshot is the good one, although the unfinished folder is newer',
        'it says: ' . brs_say(brs_ask($backup, 'newestFinished'))
    );
    brs_check(brs_ask($backup, 'unfinishedCount') === 1, 'one unfinished folder is counted, so the administrator can be told', 'counted ' . brs_say(brs_ask($backup, 'unfinishedCount')));

    $refused = $backup->restoreAll($left, false);
    brs_check($refused['success'] === false, 'restoring the whole unfinished folder is refused', brs_say($refused));
    $refused = $backup->restoreTable($left, 'tblActivityLogs');
    brs_check($refused['success'] === false, 'restoring one table from the unfinished folder is refused too', brs_say($refused));
    brs_checkSame($before, 'nothing in the database changed through any of that');

    // --- 7c. Two snapshots in the same second must not share a folder.
    //     The name is the second the snapshot starts in, so every name it
    //     could get in the next ten seconds is taken first.
    $taken = [];
    for ($i = 0; $i <= 10; $i++) {
        $name = $root . '/upgrade-' . date('Ymd-His', time() + $i);
        if (is_dir($name) === false) {
            mkdir($name, 0750);
            $taken[] = $name;
        }
    }
    $second = $backup->snapshot('proof 7, same second');
    $empty  = true;
    foreach ($taken as $name) {
        $empty = $empty && count(scandir($name)) === 2;
    }
    brs_check(
        $second['success'] === false && $empty === true,
        'a snapshot whose folder name is already taken is refused, and the folder that was there is left untouched',
        brs_say($second)
    );
    foreach ($taken as $name) {
        brs_removeFolder($name);
    }
}

/** 8 — a table file cut short is refused before anything is touched. */
function brs_proof8(): void
{
    brs_addSelfPointingRows();
    $backup = brs_backup('p8');
    $taken  = $backup->snapshot('proof 8');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    brs_damageSelfPointingRows();
    $damaged = brs_fingerprint();
    $root    = dirname($taken['directory']);

    $cases = [
        'cut 40 bytes short, checksum still in the manifest' => static function (string $file, string $dir): void {
            file_put_contents($file, substr((string) file_get_contents($file), 0, -40));
        },
        'its LAST LINE lost and no checksum to catch it (every line that remains is a good row)' => static function (string $file, string $dir): void {
            $lines = file($file);
            array_pop($lines);
            file_put_contents($file, implode('', $lines));
            brs_remanifest($dir, 'tblTasks', '');
        },
        'cut off in the middle of a row, and no checksum to catch it' => static function (string $file, string $dir): void {
            file_put_contents($file, substr((string) file_get_contents($file), 0, -60));
            brs_remanifest($dir, 'tblTasks', '');
        },
    ];
    $n = 0;
    foreach ($cases as $what => $cut) {
        $copy = $root . '/cut-' . (++$n);
        brs_copyFolder($taken['directory'], $copy);
        $cut(brs_tableFile($copy, 'tblTasks'), $copy);
        foreach ([true => 'the rehearsal', false => 'the restore'] as $dryRun => $who) {
            $result = $backup->restoreAll($copy, (bool) $dryRun);
            brs_check(
                $result['success'] === false && str_contains((string) $result['error'], 'Nothing has been changed'),
                $who . ' refuses a snapshot with one file ' . $what,
                brs_say($result)
            );
        }
        brs_checkSame($damaged, 'and nothing was touched');
    }
}

/** 9 — a restore that fails, or is killed half way, leaves the database exactly as it was (#472). */
function brs_proof9(): void
{
    brs_addSelfPointingRows();
    $root   = Brs::$root . '/p9';
    $backup = brs_backup('p9');
    $taken  = $backup->snapshot('proof 9');
    if (brs_check($taken['success'] === true, 'a snapshot is taken (' . number_format((int) $taken['rows']) . ' rows)', brs_say($taken)) === false) {
        return;
    }
    $before = brs_fingerprint();

    brs_damageSelfPointingRows();
    Brs::$writer->query('DELETE FROM tblActivityLogs WHERE logID BETWEEN ' . (BRS_BIG_ID + 10000) . ' AND ' . (BRS_BIG_ID + 10999));
    $damaged   = brs_fingerprint();
    $committed = brs_bigRowCount(Brs::$writer);

    // --- 9a. A row the database refuses, after tens of thousands were written.
    $bad = $root . '/planted-bad-row';
    brs_plantBadRow($taken['directory'], $bad);
    $result = $backup->restoreAll($bad, false);
    brs_check($result['success'] === false, 'a restore that meets a row the database refuses reports failure', brs_say($result));
    brs_checkSame($damaged, 'and the database is exactly as it was before the attempt');

    // --- 9b. The process is killed while rows are being written.
    //     A second connection that is allowed to see unfinished work
    //     ("READ UNCOMMITTED") watches the large table's row count. The moment
    //     it stops matching the saved count, the restore is in the middle of
    //     its writing, and that is when the process is killed.
    $peek = brs_connect();
    $peek->query('SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
    foreach (['restore' => 'a real restore', 'check' => 'a rehearsal'] as $job => $who) {
        $child  = brs_startChild($job, [$root, basename($taken['directory'])]);
        $midway = brs_waitFor(
            static function () use ($peek, $committed, &$child): bool {
                return brs_bigRowCount($peek) !== $committed || brs_childRunning($child) === false;
            },
            300
        );
        $writing = $midway === true && brs_childRunning($child) === true;
        proc_terminate($child['process'], 9);
        $result = brs_finishChild($child);
        brs_check($writing === true && $result === null, $who . ' was killed while it was half way through writing rows');
        // The database undoes the unfinished work once it notices the connection has gone.
        //     "Settled" means the count is back AND stays back: on its way
        //     down the count can pass through the right number for an instant.
        $settled = brs_waitFor(
            static function () use ($peek, $committed): bool {
                if (brs_bigRowCount($peek) !== $committed) {
                    return false;
                }
                usleep(300000);
                return brs_bigRowCount($peek) === $committed;
            },
            300
        );
        brs_check($settled === true, 'the database undid the unfinished work by itself');
        brs_checkSame($damaged, 'and the database is exactly as it was before ' . $who . ' started');
    }
    $peek->close();

    $result = $backup->restoreAll($taken['directory'], false);
    brs_check($result['success'] === true, 'the same snapshot then restores normally', brs_say($result));
    brs_checkSame($before, 'every value of every table is as it was');
}

/** 10 — moments in TIMESTAMP columns survive a change of the connection's time zone. */
function brs_proof10(): void
{
    // Written over the UTC connection, so these ARE the moments named.
    // 970902 and 970903 are both "01:30" on a clock in London on the night the
    // clocks go back: once in summer time, once an hour later in winter time.
    brs_sql(
        "INSERT INTO tblGroups (groupID, siteID, groupName, dateAdded, dateLastUpdated) VALUES "
        . "(970901, 1, 'Self-test group, midday', '2026-06-01 12:00:00', '2026-06-01 12:00:00'), "
        . "(970902, 1, 'Self-test group, first 01:30', '2026-10-25 00:30:00', '2026-10-25 00:30:00'), "
        . "(970903, 1, 'Self-test group, second 01:30', '2026-10-25 01:30:00', '2026-10-25 01:30:00')"
    );
    $before = brs_fingerprint();
    $moments = static function (): string {
        $rows = Brs::$reader->query('SELECT groupID, dateAdded, dateLastUpdated FROM tblGroups WHERE groupID >= ' . BRS_ID . ' ORDER BY groupID')->fetch_all();
        return implode(' | ', array_map(static fn (array $r): string => implode(' ', $r), $rows));
    };
    $want = $moments();

    foreach ([['-07:00', '+00:00'], ['Europe/London', 'Europe/London']] as $n => [$snapshotZone, $restoreZone]) {
        $taking  = brs_connect($snapshotZone);
        $backup  = brs_backup('p10-' . $n, $taking);
        $taken   = $backup->snapshot('proof 10');
        if (brs_check($taken['success'] === true, 'a snapshot is taken on a connection whose time zone is ' . $snapshotZone, brs_say($taken)) === false) {
            return;
        }
        $zoneNow = (string) $taking->query('SELECT @@session.time_zone')->fetch_row()[0];
        brs_check($zoneNow === $snapshotZone, 'and the connection has its own time zone back afterwards', 'it is now ' . $zoneNow);

        brs_sql("UPDATE tblGroups SET dateAdded = '2001-01-01 00:00:00', dateLastUpdated = '2001-01-01 00:00:00' WHERE groupID >= " . BRS_ID);

        $restoring = brs_connect($restoreZone);
        $restored  = brs_backup('p10-' . $n, $restoring)->restoreAll($taken['directory'], false);
        brs_check($restored['success'] === true, 'it is put back on a connection whose time zone is ' . $restoreZone, brs_say($restored));
        $zoneNow = (string) $restoring->query('SELECT @@session.time_zone')->fetch_row()[0];
        brs_check($zoneNow === $restoreZone, 'and that connection has its own time zone back afterwards', 'it is now ' . $zoneNow);
        brs_check($moments() === $want, 'the three moments, read in UTC, are the moments that were saved', "saved:  " . $want . "\nnow:    " . $moments());
        brs_checkSame($before, 'every value of every table is as it was');
    }

    // The same for putting ONE table back, which sets the connection's zone in
    // a place of its own. A scratch table, because a single table can only be
    // put back when nothing points at it.
    brs_sql(
        'CREATE TABLE tblZzBrsStamp (id INT PRIMARY KEY, at TIMESTAMP NULL) ENGINE=InnoDB',
        "INSERT INTO tblZzBrsStamp VALUES (1, '2026-06-01 12:00:00'), (2, '2026-10-25 00:30:00'), (3, '2026-10-25 01:30:00')"
    );
    $before = brs_fingerprint();
    $taken  = brs_backup('p10-one', brs_connect('-07:00'))->snapshot('proof 10, one table');
    if (brs_check($taken['success'] === true, 'a snapshot holding a scratch table of moments is taken at -07:00', brs_say($taken)) === false) {
        return;
    }
    brs_sql("UPDATE tblZzBrsStamp SET at = '2001-01-01 00:00:00'");
    $restoring = brs_connect('+05:30');
    $restored  = brs_backup('p10-one', $restoring)->restoreTable($taken['directory'], 'tblZzBrsStamp');
    brs_check($restored['success'] === true, 'that ONE table is put back on a connection at +05:30', brs_say($restored));
    brs_check((string) $restoring->query('SELECT @@session.time_zone')->fetch_row()[0] === '+05:30', 'and that connection has its own time zone back afterwards');
    brs_checkSame($before, 'the moments in it, read in UTC, are the moments that were saved (a one-table restore reads them in the zone they were written in)');
}

/** 11 — a record saved while the snapshot runs is in it whole or not at all. */
function brs_proof11(): void
{
    // A parent table that is read FIRST and a child table that is read LAST,
    // with the large table in between to give time to save a record.
    brs_sql(
        "CREATE TABLE tblAaBrsParent (id INT PRIMARY KEY, label VARCHAR(60) NOT NULL) ENGINE=InnoDB",
        "CREATE TABLE tblZzBrsChild (id INT PRIMARY KEY, parentID INT NOT NULL, label VARCHAR(60) NOT NULL, "
        . "CONSTRAINT fk_brs_child FOREIGN KEY (parentID) REFERENCES tblAaBrsParent (id)) ENGINE=InnoDB"
    );
    $root   = Brs::$root . '/p11';
    $backup = brs_backup('p11');

    $child  = brs_startChild('snapshot', [$root]);
    $seen   = brs_waitFor(static fn (): bool => brs_folderBeingWritten($root) !== '', 120);
    $dir    = brs_folderBeingWritten($root);
    // The parent's file is finished and the child's has not been started:
    // save a parent and its child now, as one piece of work.
    Brs::$writer->begin_transaction();
    brs_sql(
        "INSERT INTO tblAaBrsParent (id, label) VALUES (1, 'brs-parent-saved-mid-snapshot')",
        "INSERT INTO tblZzBrsChild (id, parentID, label) VALUES (1, 1, 'brs-child-saved-mid-snapshot')"
    );
    Brs::$writer->commit();
    $inTime = $seen === true && is_file($dir . '/tblZzBrsChild.jsonl') === false && is_file($dir . '/tblZzBrsChild.json') === false;
    $taken  = brs_finishChild($child);

    brs_check($inTime === true, 'a parent and its child were saved after the parent table was copied and before the child table was');
    if (brs_check(($taken['success'] ?? false) === true, 'the snapshot finished', $taken === null ? substr($child['errors'] . $child['seen'], 0, 300) : brs_say($taken)) === false) {
        return;
    }
    $hasParent = str_contains((string) file_get_contents(brs_tableFile($dir, 'tblAaBrsParent')), 'brs-parent-saved-mid-snapshot');
    $hasChild  = str_contains((string) file_get_contents(brs_tableFile($dir, 'tblZzBrsChild')), 'brs-child-saved-mid-snapshot');
    brs_check(
        $hasParent === $hasChild,
        'the snapshot holds both halves of that record or neither (it holds ' . ($hasParent !== $hasChild ? 'ONE HALF ONLY' : ($hasParent === true ? 'both' : 'neither')) . ')',
        'parent row in the snapshot: ' . var_export($hasParent, true) . '; child row in the snapshot: ' . var_export($hasChild, true)
        . '. A child without its parent can never be put back.'
    );
    $rehearsal = $backup->restoreAll($dir, true);
    brs_check($rehearsal['success'] === true, 'and the rehearsal confirms that snapshot can be put back', brs_say($rehearsal));
}

/** 12 — prune() keeps finished snapshots, and never removes a fresh unfinished folder or one it did not make. */
function brs_proof12(): void
{
    $root   = Brs::$root . '/p12';
    $backup = brs_backup('p12');
    $now    = time();
    $make   = static function (string $name, ?string $createdAt, int $changedSecondsAgo, string $manifestText = '') use ($root, $now): void {
        mkdir($root . '/' . $name);
        file_put_contents($root . '/' . $name . '/tblUsers.jsonl', '{"format":2,"table":"tblUsers","columns":["userID"],"base64":[]}' . "\n" . '{"end":true,"rows":0}' . "\n");
        if ($createdAt !== null) {
            file_put_contents($root . '/' . $name . '/_manifest.json', json_encode([
                'format' => 2, 'created_at' => $createdAt, 'reason' => 'made up for proof 12', 'time_zone' => '+00:00',
                'tables' => ['tblUsers' => ['columns' => ['userID'], 'rows' => 0, 'sha256' => '', 'file' => 'tblUsers.jsonl']],
            ]));
        } elseif ($manifestText !== '') {
            file_put_contents($root . '/' . $name . '/' . ($manifestText === 'tmp' ? '_manifest.json.tmp' : '_manifest.json'), '{"format":2,"tab');
        }
        foreach (array_merge(glob($root . '/' . $name . '/*') ?: [], [$root . '/' . $name]) as $path) {
            touch($path, $now - $changedSecondsAgo);
        }
    };
    $folders = static function () use ($root): array {
        return array_map('basename', glob($root . '/*', GLOB_ONLYDIR) ?: []);
    };

    // Two finished snapshots, and four NEWER unfinished folders: three that
    // changed a minute ago and one untouched for 49 hours.
    $make('upgrade-20261001-090000', '2026-10-01T09:00:00+00:00', 600000);
    $make('upgrade-20261002-090000', '2026-10-02T09:00:00+00:00', 500000);
    $make('upgrade-20261010-070001', null, 60);
    $make('upgrade-20261010-070002', null, 60, 'half a manifest');
    $make('upgrade-20261010-070003', null, 60, 'tmp');
    $make('upgrade-20261010-070004', null, 49 * 3600);
    $make('kept-by-hand', null, 49 * 3600);
    // A FINISHED snapshot in a folder a person named (a copy they kept), older
    // than both real ones, and an old unfinished folder whose name is a real
    // snapshot name followed by a line break. Neither is the portal's own.
    $make('kept-by-hand-finished', '2026-09-01T09:00:00+00:00', 700000);
    $make("upgrade-20261010-070005\n", null, 49 * 3600);

    $list = [];
    foreach ($backup->listSnapshots() as $entry) {
        $list[$entry['name']] = $entry['complete'] ?? 'no "complete" in the list';
    }
    brs_check(
        count($list) === 9 && array_keys($list, true, true) === ['upgrade-20261002-090000', 'upgrade-20261001-090000', 'kept-by-hand-finished'],
        'the list shows all nine folders and marks only the three with a whole manifest as finished (a folder with half a manifest is listed, not hidden)',
        brs_say($list)
    );
    brs_check((brs_ask($backup, 'newestFinished')['name'] ?? '') === 'upgrade-20261002-090000', 'the newest finished snapshot is the 2 October one', brs_say(brs_ask($backup, 'newestFinished')));
    brs_check(brs_ask($backup, 'unfinishedCount') === 4, 'four unfinished snapshot folders are counted (the hand-made folder is not one, nor is the name ending in a line break)', 'counted ' . brs_say(brs_ask($backup, 'unfinishedCount')));

    $outcome = $backup->prune(4);
    $left    = $folders();
    brs_check(
        in_array('upgrade-20261001-090000', $left, true) === true && in_array('upgrade-20261002-090000', $left, true) === true,
        'prune(4) keeps BOTH finished snapshots (it used to delete them and keep the unfinished ones)',
        'left: ' . implode(', ', $left) . ' — ' . brs_say($outcome)
    );
    brs_check(
        count(array_intersect($left, ['upgrade-20261010-070001', 'upgrade-20261010-070002', 'upgrade-20261010-070003'])) === 3,
        'the three unfinished folders that changed a minute ago are left alone (one may be being written right now)',
        'left: ' . implode(', ', $left)
    );
    brs_check(in_array('upgrade-20261010-070004', $left, true) === false, 'the unfinished folder untouched for 49 hours is removed', 'left: ' . implode(', ', $left));
    brs_check(in_array('kept-by-hand', $left, true) === true, 'a folder the portal did not make is never removed, however old', 'left: ' . implode(', ', $left));
    brs_check(
        in_array("upgrade-20261010-070005\n", $left, true) === true,
        'an old unfinished folder whose name is a snapshot name FOLLOWED BY A LINE BREAK is not the portal\'s own, and is left alone',
        'left: ' . brs_say($left)
    );

    $outcome = $backup->prune(1);
    $left    = $folders();
    brs_check(
        in_array('upgrade-20261002-090000', $left, true) === true && in_array('upgrade-20261001-090000', $left, true) === false,
        'prune(1) keeps the newer finished snapshot and removes the older',
        'left: ' . implode(', ', $left)
    );
    brs_check(
        in_array('kept-by-hand-finished', $left, true) === true && ($outcome['kept'] ?? null) === 1 && ($outcome['pruned'] ?? null) === 1,
        'a FINISHED snapshot in a folder the portal did not name is neither removed nor counted among those kept (kept 1, removed 1)',
        'left: ' . implode(', ', $left) . ' — ' . brs_say($outcome)
    );

    // The night the clocks go back: the folder named 01:10 was made AFTER the
    // one named 01:50, and is the one to keep.
    $make('upgrade-20261025-015000', '2026-10-25T01:50:00+01:00', 400000);
    $make('upgrade-20261025-011000', '2026-10-25T01:10:00+00:00', 400000);
    $backup->prune(1);
    $left = $folders();
    brs_check(
        in_array('upgrade-20261025-011000', $left, true) === true && in_array('upgrade-20261025-015000', $left, true) === false,
        'on the night the clocks go back, "newest" goes by the moment each snapshot was taken, not by its folder name',
        'left: ' . implode(', ', $left)
    );
}

/** 13 — rows pointing at each other with the strict kind of link (a parent may not be deleted while a child points at it). */
function brs_proof13(): void
{
    brs_sql(
        "CREATE TABLE tblZzBrsStrict (id INT PRIMARY KEY, parentID INT NULL, label VARCHAR(60) NOT NULL, "
        . "updatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, "
        . "CONSTRAINT fk_brs_strict FOREIGN KEY (parentID) REFERENCES tblZzBrsStrict (id)) ENGINE=InnoDB",
        "INSERT INTO tblZzBrsStrict (id, parentID, label, updatedAt) VALUES (1, NULL, 'parent', '2020-01-02 03:04:05'), "
        . "(2, NULL, 'child of 1', '2020-01-02 03:04:05'), (3, NULL, 'points forward at 4', '2020-01-02 03:04:05'), (4, NULL, 'pointed at by 3', '2020-01-02 03:04:05')",
        "UPDATE tblZzBrsStrict SET parentID = 1, updatedAt = updatedAt WHERE id = 2",
        "UPDATE tblZzBrsStrict SET parentID = 4, updatedAt = updatedAt WHERE id = 3"
    );
    $before = brs_fingerprint();
    $backup = brs_backup('p13');
    $taken  = $backup->snapshot('proof 13');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    brs_sql("UPDATE tblZzBrsStrict SET label = 'changed after the snapshot' WHERE id = 4");

    $restored = $backup->restoreAll($taken['directory'], false);
    brs_check($restored['success'] === true, 'the snapshot is put back although the table cannot simply be emptied row by row', brs_say($restored));
    brs_checkSame($before, 'every value of every table is as it was');
}

/** 14 — an unknown column type is refused by name; every known type comes back identical. */
function brs_proof14(): void
{
    $backup = brs_backup('p14');
    $root   = Brs::$root . '/p14';

    foreach (['tblZzBrsFloat' => ['ratio', 'FLOAT', 'float'], 'tblZzBrsBit' => ['flags', 'BIT(8)', 'bit']] as $table => [$column, $sqlType, $type]) {
        brs_sql('CREATE TABLE `' . $table . '` (id INT PRIMARY KEY, `' . $column . '` ' . $sqlType . ') ENGINE=InnoDB');
        $refused = $backup->snapshot('proof 14');
        brs_check(
            $refused['success'] === false
            && str_contains((string) ($refused['error'] ?? ''), $table . '.' . $column)
            && str_contains((string) ($refused['error'] ?? ''), '"' . $type . '"'),
            'a snapshot is refused when a table has a ' . $sqlType . ' column, and the message names ' . $table . '.' . $column,
            brs_say($refused)
        );
        brs_check((glob($root . '/*') ?: []) === [], 'and no folder is left behind', implode(', ', glob($root . '/*') ?: []));
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $leftover) {
            brs_removeFolder($leftover);
        }
        brs_sql('DROP TABLE `' . $table . '`');
    }

    // One column of every type on the class's two lists, with awkward values.
    brs_sql(
        "CREATE TABLE tblZzBrsTypes (id INT PRIMARY KEY, c_tinyint TINYINT, c_smallint SMALLINT, c_mediumint MEDIUMINT, "
        . "c_bigint BIGINT UNSIGNED, c_decimal DECIMAL(30,10), c_double DOUBLE, c_date DATE, c_datetime DATETIME(6), "
        . "c_timestamp TIMESTAMP NULL, c_time TIME(6), c_year YEAR, c_char CHAR(5), c_varchar VARCHAR(40) CHARACTER SET latin1, "
        . "c_tinytext TINYTEXT, c_text TEXT, c_mediumtext MEDIUMTEXT, c_longtext LONGTEXT, c_enum ENUM('x','y'), "
        . "c_set SET('a','b','c'), c_json JSON, c_binary BINARY(4), c_varbinary VARBINARY(16), c_tinyblob TINYBLOB, "
        . "c_blob BLOB, c_mediumblob MEDIUMBLOB, c_longblob LONGBLOB, c_geometry GEOMETRY, c_point POINT) ENGINE=InnoDB",
        "INSERT INTO tblZzBrsTypes VALUES (1, -128, 32767, -8388608, 18446744073709551615, 12345678901234567890.0123456789, "
        . "0.1, '2026-10-25', '2026-10-25 01:30:00.123456', '2026-10-25 00:30:00', '-838:59:58.999999', 2026, 'ab', 'éèü', "
        . "'tiny', CONCAT('line1', CHAR(10), 'tab', CHAR(9), 'zero', CHAR(0), 'sep', CONVERT(UNHEX('E280A8') USING utf8mb4), '🍂', CHAR(92), CHAR(34)), "
        . "'medium', 'long', 'y', 'a,c', '{\"a\": [1, 2.5, \"é🍂\"], \"b\": null}', UNHEX('00FF1080'), UNHEX('FFFE00'), "
        . "UNHEX('00'), UNHEX('00FF10800A0D'), UNHEX('FF'), UNHEX('0000'), ST_GeomFromText('LINESTRING(0 0, 1 1)'), POINT(1.5, -2))",
        "INSERT INTO tblZzBrsTypes (id, c_double, c_decimal, c_varchar, c_text, c_binary, c_blob) VALUES "
        . "(2, 1e308, -0.0000000001, '', '', UNHEX('00000000'), ''), (3, 5e-324, 0, NULL, NULL, NULL, NULL), (4, 0.3333333333333333, 1, 'x', 'y', UNHEX('41420000'), UNHEX('41'))"
    );
    $inTable = array_map('strval', array_column(Brs::$reader->query(
        "SELECT DISTINCT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblZzBrsTypes'"
    )->fetch_all(), 0));
    $lists = defined(DbBackup::class . '::TEXT_TYPES') === true ? array_merge(DbBackup::TEXT_TYPES, DbBackup::BYTE_TYPES) : [];
    sort($inTable);
    sort($lists);
    brs_check(
        $inTable === $lists,
        'the scratch table has one column of EVERY type on the class\'s two lists, and of no other (' . count($lists) . ' types)',
        'on the lists but not proved here: ' . implode(', ', array_diff($lists, $inTable)) . '; here but not on the lists: ' . implode(', ', array_diff($inTable, $lists))
    );
    // A copy the backup does not touch (no "tbl" prefix), to compare the
    // DOUBLE column inside the database, where the comparison is exact.
    brs_sql('CREATE TABLE brs_types_copy AS SELECT id, c_double FROM tblZzBrsTypes');
    $before = brs_fingerprint();

    $taken = $backup->snapshot('proof 14');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    brs_sql('DELETE FROM tblZzBrsTypes WHERE id = 2', "UPDATE tblZzBrsTypes SET c_double = 7, c_blob = UNHEX('01'), c_text = 'changed'");
    $restored = $backup->restoreAll($taken['directory'], false);
    brs_check($restored['success'] === true, 'the snapshot is put back', brs_say($restored));
    brs_checkSame($before, 'every value of every type is as it was');
    $unequal = (int) Brs::$reader->query(
        'SELECT COUNT(*) FROM brs_types_copy c LEFT JOIN tblZzBrsTypes t ON t.id = c.id WHERE NOT (t.c_double <=> c.c_double) OR t.id IS NULL'
    )->fetch_row()[0];
    brs_check($unequal === 0, 'the DOUBLE values are exactly equal, compared inside the database', $unequal . ' row(s) differ');
}

/** 16 — a link added AFTER the snapshot was taken, and a pointer at a row that is gone. */
function brs_proof16(): void
{
    $backup = brs_backup('p16');

    // --- The half that must WORK: the link's own rule is "empty the pointer".
    //     Three sessions as they could stand before migration 210: one for a
    //     live event, one for an event deleted long ago (nothing stopped that
    //     then), one for no event.
    brs_sessionLink(false);
    brs_sql(
        "INSERT INTO tblEvents (eventID, siteID, eventName, eventSlug, startDateTime, timezone) VALUES (970501, 1, 'A live event', 'brs-live', '2026-11-01 10:00:00', 'UTC')",
        "INSERT INTO tblAttendanceServiceTypes (serviceTypeID, typeName, typeSlug) VALUES (970001, 'Self-test service', 'brs-service')",
        "INSERT INTO tblAttendanceSessions (sessionID, siteID, serviceTypeID, eventID, sessionDate, createdAt, updatedAt) VALUES "
        . "(970001, 1, 970001, 970501, '2026-11-01', '2020-01-02 03:04:05', '2020-01-02 03:04:05'), "
        . "(970002, 1, 970001, 970777, '2026-11-08', '2020-01-02 03:04:05', '2020-01-02 03:04:05'), "
        . "(970003, 1, 970001, NULL,   '2026-11-15', '2020-01-02 03:04:05', '2020-01-02 03:04:05')"
    );
    $taken = $backup->snapshot('proof 16, before the link');
    if (brs_check($taken['success'] === true, 'a snapshot is taken BEFORE the link exists, holding a session whose event is gone', brs_say($taken)) === false) {
        return;
    }

    // What migration 210 does: empty the pointers at events that are gone
    // (holding "last changed" still), then add the link.
    brs_sql('UPDATE `tblAttendanceSessions` SET `eventID` = NULL, `updatedAt` = `updatedAt` WHERE `eventID` IS NOT NULL '
          . 'AND NOT EXISTS (SELECT 1 FROM `tblEvents` WHERE `tblEvents`.`eventID` = `tblAttendanceSessions`.`eventID`)');
    brs_sessionLink(true);
    // The database as the migration left it is exactly what the restore
    // should bring back: the dead pointer empty, everything else as saved.
    $afterMigration = brs_fingerprint();

    brs_sql("UPDATE tblAttendanceSessions SET notes = 'changed after the snapshot' WHERE sessionID = 970001", 'DELETE FROM tblAttendanceSessions WHERE sessionID = 970003');
    $damaged = brs_fingerprint();

    $rehearsal = $backup->restoreAll($taken['directory'], true);
    brs_check($rehearsal['success'] === true, 'the rehearsal says the snapshot can be put back', brs_say($rehearsal));
    brs_check(
        ($rehearsal['pointers_emptied'] ?? null) === ['tblAttendanceSessions.eventID' => 1],
        'and reports that one pointer would be emptied, naming tblAttendanceSessions.eventID',
        brs_say($rehearsal['pointers_emptied'] ?? 'no count in the result')
    );
    brs_checkSame($damaged, 'the rehearsal changed nothing');

    $restored = $backup->restoreAll($taken['directory'], false);
    brs_check($restored['success'] === true, 'the snapshot is put back although the link was added after it was taken', brs_say($restored));
    brs_check(
        ($restored['pointers_emptied'] ?? null) === ['tblAttendanceSessions.eventID' => 1]
        && str_contains(implode(' ', $restored['warnings'] ?? []), 'tblAttendanceSessions.eventID (1)'),
        'the restore reports the same count, and says so in words',
        brs_say($restored)
    );
    $rows = Brs::$reader->query('SELECT sessionID, eventID, updatedAt FROM tblAttendanceSessions WHERE sessionID >= ' . BRS_ID . ' ORDER BY sessionID')->fetch_all();
    brs_check(
        $rows === [['970001', '970501', '2020-01-02 03:04:05'], ['970002', null, '2020-01-02 03:04:05'], ['970003', null, '2020-01-02 03:04:05']],
        'the live pointer is kept, the dead one is empty, and "last changed" is untouched on all three sessions',
        brs_say($rows)
    );
    brs_checkSame($afterMigration, 'every other value of every table is as it was saved');

    // --- The half that must be REFUSED: a link with any other rule.
    //     The pointer column MAY be empty here, on purpose, so the only thing
    //     standing in the way of emptying it is the link's own rule.
    brs_sql(
        'CREATE TABLE tblAaBrsParent (id INT PRIMARY KEY, label VARCHAR(60) NOT NULL) ENGINE=InnoDB',
        'CREATE TABLE tblZzBrsChild (id INT PRIMARY KEY, parentID INT NULL, label VARCHAR(60) NOT NULL, KEY idx_brs_child (parentID)) ENGINE=InnoDB',
        "INSERT INTO tblAaBrsParent VALUES (1, 'the only parent')",
        "INSERT INTO tblZzBrsChild VALUES (1, 1, 'has a parent'), (2, 424242, 'points at a parent that is gone')",
        // The same for a table that points at ITSELF (used at the end).
        'CREATE TABLE tblZzBrsStrict (id INT PRIMARY KEY, parentID INT NULL, label VARCHAR(60) NOT NULL, KEY idx_brs_strict (parentID)) ENGINE=InnoDB',
        "INSERT INTO tblZzBrsStrict VALUES (1, NULL, 'a row'), (2, 1, 'points at row 1'), (3, 515151, 'points at a row of its own table that is gone')"
    );
    $taken = $backup->snapshot('proof 16, a strict link');
    if (brs_check($taken['success'] === true, 'a second snapshot is taken, holding a scratch row whose parent is gone', brs_say($taken)) === false) {
        return;
    }
    brs_sql('DELETE FROM tblZzBrsChild WHERE id = 2');
    foreach (['' => 'the ordinary rule (refuse)', ' ON DELETE CASCADE' => 'the rule "delete the child too"'] as $rule => $words) {
        brs_sql('ALTER TABLE tblZzBrsChild ADD CONSTRAINT fk_brs_child FOREIGN KEY (parentID) REFERENCES tblAaBrsParent (id)' . $rule);
        $state = brs_fingerprint();
        foreach ([true => 'the rehearsal', false => 'the restore'] as $dryRun => $who) {
            $result = $backup->restoreAll($taken['directory'], (bool) $dryRun);
            brs_check(
                $result['success'] === false
                && str_contains((string) $result['error'], 'tblZzBrsChild')
                && str_contains((string) $result['error'], 'parentID')
                && str_contains((string) $result['error'], '424242'),
                $who . ' REFUSES when the link added since has ' . $words . ', naming the table, the column and the missing row',
                brs_say($result)
            );
        }
        brs_checkSame($state, 'and the database is exactly as it was');
        brs_sql('ALTER TABLE tblZzBrsChild DROP FOREIGN KEY fk_brs_child');
    }

    // --- The same two halves for a table pointing at ITSELF, whose pointers
    //     are filled in by a separate step of the restore.
    brs_sql('DELETE FROM tblZzBrsStrict WHERE id = 3', 'ALTER TABLE tblZzBrsStrict ADD CONSTRAINT fk_brs_strict FOREIGN KEY (parentID) REFERENCES tblZzBrsStrict (id)');
    $state  = brs_fingerprint();
    $result = $backup->restoreAll($taken['directory'], false);
    brs_check(
        $result['success'] === false && str_contains((string) $result['error'], 'tblZzBrsStrict') && str_contains((string) $result['error'], '515151'),
        'a pointer at a missing row of the SAME table is refused when that link has the ordinary rule',
        brs_say($result)
    );
    brs_checkSame($state, 'and the database is exactly as it was');
    brs_sql(
        'ALTER TABLE tblZzBrsStrict DROP FOREIGN KEY fk_brs_strict',
        'ALTER TABLE tblZzBrsStrict ADD CONSTRAINT fk_brs_strict FOREIGN KEY (parentID) REFERENCES tblZzBrsStrict (id) ON DELETE SET NULL'
    );
    // Putting that ONE table back must refuse the dead pointer even now that
    // the link's rule is "empty the pointer": only a whole restore, which
    // counts and reports what it empties, may do that.
    $state  = brs_fingerprint();
    $result = $backup->restoreTable($taken['directory'], 'tblZzBrsStrict');
    brs_check(
        $result['success'] === false && str_contains((string) ($result['error'] ?? ''), 'left exactly as it was'),
        'putting that ONE table back refuses the dead pointer, although the link\'s rule is "empty the pointer"',
        brs_say($result)
    );
    brs_checkSame($state, 'and the table is exactly as it was');
    $result = $backup->restoreAll($taken['directory'], false);
    $rows   = Brs::$reader->query('SELECT id, parentID FROM tblZzBrsStrict ORDER BY id')->fetch_all();
    brs_check(
        $result['success'] === true
        && ($result['pointers_emptied'] ?? null) === ['tblZzBrsStrict.parentID' => 1]
        && $rows === [['1', null], ['2', '1'], ['3', null]],
        'and is emptied and counted when that link says "empty the pointer" (the live pointer beside it is kept)',
        brs_say($result) . ' rows: ' . brs_say($rows)
    );

    // --- A link of TWO columns is never emptied, whatever its rule. The dead
    //     pair (7, 7) is chosen so that its FIRST column matches no parent
    //     either: code that treated the link as a link of one column would
    //     empty that column, and the database would then accept the row.
    brs_sql(
        'CREATE TABLE tblAaBrsPairParent (a INT NOT NULL, b INT NOT NULL, PRIMARY KEY (a, b)) ENGINE=InnoDB',
        'CREATE TABLE tblZzBrsPair (id INT PRIMARY KEY, a INT NULL, b INT NULL, KEY idx_brs_pair (a, b)) ENGINE=InnoDB',
        'INSERT INTO tblAaBrsPairParent VALUES (1, 1)',
        'INSERT INTO tblZzBrsPair VALUES (1, 1, 1), (2, 7, 7)'
    );
    $taken = $backup->snapshot('proof 16, a link of two columns');
    if (brs_check($taken['success'] === true, 'a third snapshot is taken, holding a row whose PAIR of pointers matches no row', brs_say($taken)) === false) {
        return;
    }
    brs_sql(
        'DELETE FROM tblZzBrsPair WHERE id = 2',
        'ALTER TABLE tblZzBrsPair ADD CONSTRAINT fk_brs_pair FOREIGN KEY (a, b) REFERENCES tblAaBrsPairParent (a, b) ON DELETE SET NULL'
    );
    $state = brs_fingerprint();
    foreach ([true => 'the rehearsal', false => 'the restore'] as $dryRun => $who) {
        $result = $backup->restoreAll($taken['directory'], (bool) $dryRun);
        brs_check(
            $result['success'] === false && ($result['pointers_emptied'] ?? null) === [] && str_contains((string) $result['error'], 'tblZzBrsPair') === true,
            $who . ' REFUSES a dead pointer made of two columns, although that link\'s rule is "empty the pointer": nothing is guessed about half a pointer',
            brs_say($result)
        );
    }
    brs_checkSame($state, 'and the database is exactly as it was');
}

/** 17 — putting ONE table back. */
function brs_proof17(): void
{
    brs_addSelfPointingRows();
    // A setting somebody edited, so the snapshot holds one. (Its leftover twin
    // used to be planted in the file here; that case moved to tblRoutes below
    // when tblSettings stopped being allowed on its own.)
    brs_sql("INSERT INTO tblSettings (settingID, siteID, settingKey, settingValue, defaultValue, isSensitive, updatedAt) "
          . "VALUES (970010, NULL, 'brs.selftest.setting', 'edited by an administrator', 'the default', 0, '2026-01-02 00:00:00')");
    // 🏠 And a per-ORGANISATION row of this proof's own, for the old-form
    //    restore's cascade to take and #694 to keep: proof 6 explains why this
    //    can no longer come from the install script (#942 seeds no country).
    brs_sql("INSERT INTO tblSettings (settingID, siteID, settingKey, settingValue, defaultValue, isSensitive, updatedAt) "
          . "VALUES (970012, 1, 'org.address.countryCode', 'FR', '', 0, '2026-01-02 00:00:00')");
    // Kept so this proof can mend the world it breaks: the starting set
    // (Brs::$heldBackBase) does not hold the row just added.
    $heldBackWas = brs_savedHeldBack();
    $before = brs_fingerprint();
    $backup = brs_backup('p17');

    $taken = $backup->snapshot('proof 17');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    $old = Brs::$root . '/p17/upgrade-20260901-120000';
    brs_legacySnapshot(brs_connect(), $old);

    foreach (['the new form' => $taken['directory'], 'the old form' => $old] as $form => $dir) {
        brs_damageSelfPointingRows();
        $result = $backup->restoreTable($dir, 'tblTasks');
        brs_check($result['success'] === true, 'tblTasks alone is put back from ' . $form . ', self-pointing rows included', brs_say($result));
        $tasks = brs_fingerprint();
        brs_check(($tasks['tblTasks'] ?? '') === $before['tblTasks'], 'and tblTasks is exactly as it was', 'tblTasks differs');

        $result = $backup->restoreTable($dir, 'tblVenues');
        brs_check(
            $result['success'] === false && str_contains((string) ($result['error'] ?? ''), 'other tables point at it'),
            'a table other tables point at is still refused on its own (' . $form . ')',
            brs_say($result)
        );
        $restored = $backup->restoreAll($dir, false);
        brs_check($restored['success'] === true, 'the whole of ' . $form . ' snapshot then restores', brs_say($restored));
        // 🧱 The OLD form holds `tblMigrations`, `tblSettings` and
        //    `tblTotpBackupCodes` back, and restoring `tblSites` — which it does
        //    not hold back — cascades away any setting row belonging to an
        //    organisation. So only the NEW form can promise every table. Proof 6
        //    is where that behaviour is proved, warnings and all;
        //    brs_putHeldBackRows() explains the mechanism.
        if ($form === 'the old form') {
            // 🧹 Since #694 the restore KEEPS the rows the cascade took, so the
            //    holding table now has rows in it. Cleared here, where they are
            //    caused, with the count checked rather than swept — a silent
            //    clear would go on passing the day the rescue stopped working.
            //    Proof 27 is the test OF the kept rows.
            brs_check(brs_clearHeldRows() > 0, 'the old-form restore KEPT the rows its cascade took, rather than losing them (#694)');
            brs_checkSameExcept($before, brs_heldBack(), 'every value of every other table is as it was');
        } else {
            brs_check(brs_clearHeldRows() === 0, 'a NEW-form restore holds nothing back, so it keeps nothing: the holding table stays empty (#694)');
            brs_checkSame($before, 'every value of every table is as it was');
        }
    }

    // 🩹 Mend what the old-form restore above could not put back, so the rest of
    //    this proof compares against the world it started in. brs_reset() does
    //    this between proofs; inside one, the proof that breaks it mends it.
    brs_putHeldBackRows($heldBackWas);
    brs_checkSame($before, 'and once the held-back rows are put back, the whole database is as it was');

    // tblSettings is no longer allowed on its own (see proof 26), so this
    // duplicate-row case USED to be done on it and had to move. The table now
    // used, tblRoutes, is the same shape of problem: a unique key on one
    // column (routeKey) that a snapshot taken before that key existed can
    // break twice over.
    $answer = $backup->restoreTable($taken['directory'], 'tblSettings');
    brs_check(
        $answer['success'] === false && str_contains((string) ($answer['error'] ?? ''), 'cannot be put back on its own') === true,
        'tblSettings on its own is refused now (proof 26 has the whole story; this check is here so proof 17 cannot quietly start passing again if the guard goes)',
        brs_say($answer)
    );

    // A snapshot from before a "no two rows the same" rule holds a duplicate.
    // It must be left out and counted, and the row that was already in the
    // table must be the one that survives.
    $copy  = Brs::$root . '/p17/with-a-duplicate-route';
    brs_copyFolder($taken['directory'], $copy);
    $file  = $copy . '/tblRoutes.jsonl';
    $lines = file($file, FILE_IGNORE_NEW_LINES);
    $head  = json_decode($lines[0], true);
    $at    = array_flip($head['columns']);
    $first = null;
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (is_array($row) === true && array_is_list($row) === true) {
            $first = $row;
            break;
        }
    }
    if (brs_check($first !== null, 'the snapshot file holds at least one address') === false) {
        return;
    }
    // The twin: a different identity number, the SAME routeKey. Added at the
    // END of the file, so the real row is offered first and the twin is the
    // one the database turns away.
    $twin = $first;
    $twin[$at['routeID']] = '970020';
    array_pop($lines);                       // the file's own "end" line
    $lines[] = json_encode($twin, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $lines[] = json_encode(['end' => true, 'rows' => count($lines) - 1]);
    $text    = implode("\n", $lines) . "\n";
    file_put_contents($file, $text);
    brs_remanifest($copy, 'tblRoutes', hash('sha256', $text), count($lines) - 2);

    brs_sql("UPDATE tblRoutes SET targetFile = 'changed/after/the/snapshot.php' WHERE routeID = " . (int) $first[$at['routeID']]);
    $result = $backup->restoreTable($copy, 'tblRoutes');
    brs_check(
        $result['success'] === true && ($result['skipped_duplicates'] ?? 0) === 1,
        'a table is put back with one duplicate row left out and counted',
        brs_say($result)
    );
    brs_checkSame($before, 'and the row that survived is the one the snapshot really held: every value of every table is as it was');

    // A single-table restore that fails must leave the table as it was.
    $bad = Brs::$root . '/p17/planted-bad-task';
    brs_copyFolder($taken['directory'], $bad);
    $file   = $bad . '/tblTasks.jsonl';
    $edited = str_replace('"Newer task"', '"Newer task","more values than columns"', (string) file_get_contents($file));
    file_put_contents($file, $edited);
    brs_remanifest($bad, 'tblTasks', hash('sha256', $edited));
    brs_damageSelfPointingRows();
    $damaged = brs_fingerprint();
    $result  = $backup->restoreTable($bad, 'tblTasks');
    brs_check($result['success'] === false, 'a single-table restore from a file with a row that cannot be read is refused', brs_say($result));
    brs_checkSame($damaged, 'and nothing was touched');
}

/** 18 — a restore never says yes while changing a value, whatever the host's own strictness. */
function brs_proof18(): void
{
    $backup = brs_backup('p18');
    $loose  = static function (): mysqli {
        // As some shared hosts run: nothing is refused, values are "made to fit".
        $db = brs_connect('-07:00');
        $db->query("SET SESSION sql_mode = ''");
        return $db;
    };
    $quiet  = static function () use ($loose): mysqli {
        // The same, with the database's NOTES switched off as well. Rounding a
        // decimal and cutting spaces off the end of a text are reported only
        // as notes, and a session set like this does not count them: a
        // restore on one used to say yes and bring back the changed value.
        $db = $loose();
        $db->query('SET SESSION sql_notes = 0');
        return $db;
    };

    // --- Columns changed AFTER the snapshot was taken, as a migration does.
    //     Each case: the changes, and the column whose saved value no longer fits.
    $cases = [
        'a text column made shorter' => ['a', ['UPDATE tblZzBrsDrift SET a = LEFT(a, 5)', 'ALTER TABLE tblZzBrsDrift MODIFY a VARCHAR(5) NULL']],
        'a number column made smaller' => ['b', ['UPDATE tblZzBrsDrift SET b = 1', 'ALTER TABLE tblZzBrsDrift MODIFY b SMALLINT NULL']],
        'a column that may no longer be empty' => ['a', ["UPDATE tblZzBrsDrift SET a = 'x' WHERE a IS NULL", 'ALTER TABLE tblZzBrsDrift MODIFY a VARCHAR(50) NOT NULL']],
        'a column turned into a list of choices' => ['a', ["UPDATE tblZzBrsDrift SET a = 'short'", "ALTER TABLE tblZzBrsDrift MODIFY a ENUM('short','other') NULL"]],
        'a decimal column given fewer places (the database only NOTES that it rounded)' => ['c', ['UPDATE tblZzBrsDrift SET c = ROUND(c, 1)', 'ALTER TABLE tblZzBrsDrift MODIFY c DECIMAL(12,1) NULL']],
        'a text column made shorter than the spaces at the end of a value (the database only NOTES that it cut them)' => ['d', ['UPDATE tblZzBrsDrift SET d = RTRIM(d)', 'ALTER TABLE tblZzBrsDrift MODIFY d VARCHAR(5) NULL']],
    ];
    foreach ($cases as $what => [$column, $changes]) {
        brs_sql(
            'DROP TABLE IF EXISTS tblZzBrsDrift',
            'CREATE TABLE tblZzBrsDrift (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, a VARCHAR(50) NULL, b INT NULL, c DECIMAL(12,4) NULL, d VARCHAR(20) NULL) ENGINE=InnoDB',
            "INSERT INTO tblZzBrsDrift (a, b, c, d) VALUES ('a long value that needs all its room', 70000, 1.2345, 'abc     '), (NULL, NULL, NULL, NULL), ('short', -1, 2.5, 'x')"
        );
        brs_waitFor(static fn (): bool => is_dir(Brs::$root . '/p18/upgrade-' . date('Ymd-His')) === false, 3);
        $taken = $backup->snapshot('proof 18');
        if (brs_check($taken['success'] === true, $what . ': a snapshot is taken first', brs_say($taken)) === false) {
            return;
        }
        brs_sql(...$changes);
        $live = brs_fingerprint();

        $kinds = ['a connection whose sql_mode is empty' => $loose];
        if (str_contains($what, 'only NOTES') === true) {
            $kinds['a connection that has the database\'s notes switched off as well (sql_notes = 0)'] = $quiet;
        }
        $runs = [
            'the rehearsal'         => static fn (mysqli $db): array => brs_backup('p18', $db)->restoreAll($taken['directory'], true),
            'the restore'           => static fn (mysqli $db): array => brs_backup('p18', $db)->restoreAll($taken['directory'], false),
            'the one-table restore' => static fn (mysqli $db): array => brs_backup('p18', $db)->restoreTable($taken['directory'], 'tblZzBrsDrift'),
        ];
        foreach ($kinds as $kind => $connect) {
            foreach ($runs as $who => $run) {
                $db     = $connect();
                $answer = $run($db);
                brs_check(
                    $answer['success'] === false
                    && str_contains((string) $answer['error'], "'" . $column . "'") === true
                    && str_contains((string) $answer['error'], 'never knowingly puts back a changed value') === true,
                    $what . ': ' . $who . ' is REFUSED on ' . $kind . ', and the reason names the column',
                    brs_say($answer)
                );
                if ($connect === $quiet) {
                    $now = $db->query('SELECT @@session.sql_notes, @@session.sql_mode')->fetch_row();
                    brs_check($now === ['0', ''], 'and afterwards that connection still has its notes switched off and its sql_mode empty: both were put back', brs_say($now));
                }
            }
        }
        brs_checkSame($live, $what . ': and the database is exactly as it was after every one of them');
    }
    brs_sql('DROP TABLE IF EXISTS tblZzBrsDrift');

    // --- A change the database notes ONLY WHEN A POINTER IS FILLED IN. A row
    //     points at another row of its own table by a text key, and its
    //     pointer was saved with spaces at its end (the database treats
    //     'abc' and 'abc     ' as the same key in this kind of column). A
    //     later migration made the pointer column shorter. Each row first
    //     goes in with its pointer EMPTY, which raises nothing; the note
    //     comes when the pointer is filled in afterwards, and that second
    //     step must refuse on a note exactly as the first does.
    brs_sql(
        'CREATE TABLE tblZzBrsSpaces (code VARCHAR(8) NOT NULL PRIMARY KEY, parentCode VARCHAR(8) NULL, '
        . 'CONSTRAINT fk_brs_spaces FOREIGN KEY (parentCode) REFERENCES tblZzBrsSpaces (code) ON DELETE SET NULL) '
        . 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        "INSERT INTO tblZzBrsSpaces VALUES ('abc', NULL)",
        "INSERT INTO tblZzBrsSpaces VALUES ('def', 'abc     ')"
    );
    brs_waitFor(static fn (): bool => is_dir(Brs::$root . '/p18/upgrade-' . date('Ymd-His')) === false, 3);
    $taken = $backup->snapshot('proof 18, a pointer saved with spaces at its end');
    brs_sql(
        'ALTER TABLE tblZzBrsSpaces DROP FOREIGN KEY fk_brs_spaces',
        'UPDATE tblZzBrsSpaces SET parentCode = RTRIM(parentCode)',
        'ALTER TABLE tblZzBrsSpaces MODIFY parentCode VARCHAR(5) NULL',
        'ALTER TABLE tblZzBrsSpaces ADD CONSTRAINT fk_brs_spaces FOREIGN KEY (parentCode) REFERENCES tblZzBrsSpaces (code) ON DELETE SET NULL'
    );
    $live    = brs_fingerprint();
    $answers = [
        'the rehearsal'         => brs_backup('p18')->restoreAll((string) $taken['directory'], true),
        'the restore'           => brs_backup('p18')->restoreAll((string) $taken['directory'], false),
        'the one-table restore' => brs_backup('p18')->restoreTable((string) $taken['directory'], 'tblZzBrsSpaces'),
    ];
    foreach ($answers as $who => $answer) {
        brs_check(
            $taken['success'] === true && $answer['success'] === false
            && str_contains((string) $answer['error'], 'Could not fill in a pointer in tblZzBrsSpaces') === true
            && str_contains((string) $answer['error'], "'parentCode'") === true
            && str_contains((string) $answer['error'], 'never knowingly puts back a changed value') === true,
            'a pointer whose value the database would cut short, noted ONLY when the pointer is filled in: ' . $who . ' is REFUSED, naming the column',
            brs_say($answer)
        );
    }
    brs_checkSame($live, 'and the database is exactly as it was after all three');
    brs_sql('DROP TABLE tblZzBrsSpaces');

    // --- Values a strict server refuses but a loose one may already hold:
    //     dates of zero, a date that does not exist, a row numbered 0. They
    //     were in the database, so they must go back exactly as they were.
    brs_sql('CREATE TABLE tblZzBrsZero (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, d DATE NULL, dt DATETIME NULL, ts TIMESTAMP NULL, label VARCHAR(30) NOT NULL) ENGINE=InnoDB');
    $modeWas = (string) Brs::$writer->query('SELECT @@session.sql_mode')->fetch_row()[0];
    brs_sql(
        "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO,ALLOW_INVALID_DATES'",
        "INSERT INTO tblZzBrsZero (id, d, dt, ts, label) VALUES (0, '0000-00-00', '0000-00-00 00:00:00', '0000-00-00 00:00:00', 'the row numbered 0'), "
        . "(7, '2026-00-00', '2026-02-31 10:00:00', NULL, 'a month of zero, 31 February')",
        "SET SESSION sql_mode = '" . $modeWas . "'"
    );
    $rows = Brs::$reader->query('SELECT id, d, dt, ts FROM tblZzBrsZero ORDER BY id')->fetch_all();
    brs_check(
        $rows === [['0', '0000-00-00', '0000-00-00 00:00:00', '0000-00-00 00:00:00'], ['7', '2026-00-00', '2026-02-31 10:00:00', null]],
        'a row numbered 0, dates of zero and a date that does not exist are really in the database',
        brs_say($rows)
    );
    $before = brs_fingerprint();
    brs_waitFor(static fn (): bool => is_dir(Brs::$root . '/p18/upgrade-' . date('Ymd-His')) === false, 3);
    $taken  = $backup->snapshot('proof 18, zero dates');
    if (brs_check($taken['success'] === true, 'a snapshot holding them is taken', brs_say($taken)) === false) {
        return;
    }
    foreach (['set as the server sets it (strict)' => brs_connect('-07:00'), 'whose sql_mode is empty' => $loose()] as $kind => $db) {
        foreach (['the whole restore' => false, 'the one-table restore' => true] as $who => $oneTable) {
            brs_sql("UPDATE tblZzBrsZero SET label = 'changed after the snapshot'", 'DELETE FROM tblZzBrsZero WHERE id = 7');
            $settings = brs_sessionSettings($db);
            $answer   = $oneTable === true
                ? brs_backup('p18', $db)->restoreTable($taken['directory'], 'tblZzBrsZero')
                : brs_backup('p18', $db)->restoreAll($taken['directory'], false);
            brs_check($answer['success'] === true, $who . ' puts them back on a connection ' . $kind, brs_say($answer));
            brs_checkSame($before, 'every value is as it was: the row is still numbered 0 and the dates are the same dates');
            brs_check(
                brs_sessionSettings($db) === $settings,
                'and that connection\'s own settings (sql_mode, time zone and every other) are exactly as they were before',
                brs_say(array_diff_assoc(brs_sessionSettings($db), $settings))
            );
        }
    }

    // --- The connection's settings after a restore that FAILS, and after a rehearsal.
    $bad = Brs::$root . '/p18/planted-bad-row';
    brs_copyFolder($taken['directory'], $bad);
    $file   = $bad . '/tblZzBrsZero.jsonl';
    $edited = str_replace('"the row numbered 0"', '"a label far longer than the thirty letters this column holds"', (string) file_get_contents($file), $changed);
    file_put_contents($file, $edited);
    brs_remanifest($bad, 'tblZzBrsZero', hash('sha256', $edited));
    $state = brs_fingerprint();
    foreach (['a restore that fails' => [$bad, false], 'a one-table restore that fails' => [$bad, null], 'a rehearsal' => [$taken['directory'], true]] as $who => [$dir, $dryRun]) {
        $db       = $loose();
        $settings = brs_sessionSettings($db);
        $answer   = $dryRun === null ? brs_backup('p18', $db)->restoreTable($dir, 'tblZzBrsZero') : brs_backup('p18', $db)->restoreAll($dir, $dryRun);
        brs_check($changed === 1 && $answer['success'] === ($dryRun === true), $who . ' ends as it should', brs_say($answer));
        brs_check(
            brs_sessionSettings($db) === $settings && (string) $db->query('SELECT @@session.sql_mode')->fetch_row()[0] === '',
            'after ' . $who . ' the connection\'s own settings are exactly as they were (sql_mode still empty, time zone still -07:00)',
            brs_say(array_diff_assoc(brs_sessionSettings($db), $settings))
        );
    }
    brs_checkSame($state, 'and the database is exactly as it was after all three');
    brs_sql('DROP TABLE tblZzBrsZero');

    // --- WHAT STRICTNESS COSTS, proved so that nobody is surprised by it: a
    //     value the database kept only because it was loose (a text not on a
    //     column's list, stored as an empty text) is REFUSED, with the reason,
    //     because no setting lets it be put back unchanged.
    brs_sql(
        "CREATE TABLE tblZzBrsChoice (id INT PRIMARY KEY, e ENUM('a','b') NULL) ENGINE=InnoDB",
        "SET SESSION sql_mode = ''",
        "INSERT INTO tblZzBrsChoice VALUES (1, 'a'), (2, 'not on the list')",
        "SET SESSION sql_mode = '" . $modeWas . "'"
    );
    brs_waitFor(static fn (): bool => is_dir(Brs::$root . '/p18/upgrade-' . date('Ymd-His')) === false, 3);
    $taken = $backup->snapshot('proof 18, a value not on a list');
    $state = brs_fingerprint();
    $answer = brs_backup('p18', $loose())->restoreAll((string) $taken['directory'], true);
    brs_check(
        $taken['success'] === true && $answer['success'] === false && str_contains((string) $answer['error'], "'e'") === true
        && str_contains((string) $answer['error'], 'first saved by a database set to accept anything') === true,
        'a value the database kept only because it was loose (not on its column\'s list) is refused by the rehearsal, with the reason, never altered',
        brs_say($answer)
    );
    brs_checkSame($state, 'and the database is exactly as it was');
}

/** 19 — names and folders. */
function brs_proof19(): void
{
    brs_addSelfPointingRows();
    $root   = Brs::$root . '/p19';
    $backup = brs_backup('p19');
    $taken  = $backup->snapshot('proof 19');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    $good = basename($taken['directory']);
    brs_damageSelfPointingRows();
    $damaged = brs_fingerprint();

    // --- A snapshot that is NOT in the backups folder is not opened, however it is named.
    $outside = Brs::$root . '/p19-outside';
    mkdir($outside, 0750);
    brs_copyFolder($taken['directory'], $outside . '/a-good-snapshot');
    symlink($outside . '/a-good-snapshot', $root . '/link-to-a-snapshot-outside');
    $ways = [
        'its real path'                        => $outside . '/a-good-snapshot',
        'a path that climbs out of the folder' => $root . '/' . $good . '/../../p19-outside/a-good-snapshot',
        'a link inside the folder'             => $root . '/link-to-a-snapshot-outside',
    ];
    foreach ($ways as $how => $path) {
        $answers = [$backup->restoreAll($path, true), $backup->restoreAll($path, false), $backup->restoreTable($path, 'tblTasks')];
        $refused = 0;
        foreach ($answers as $answer) {
            $refused += $answer['success'] === false && str_contains((string) $answer['error'], 'not in the backups folder') === true ? 1 : 0;
        }
        brs_check($refused === 3, 'a good snapshot OUTSIDE the backups folder, reached by ' . $how . ', is refused by the rehearsal, the restore and the one-table restore', brs_say($answers));
    }
    brs_checkSame($damaged, 'and nothing in the database changed');
    // The page's Inspect reads a manifest through manifestOf(): the same door.
    $viaLink = $backup->manifestOf('link-to-a-snapshot-outside');
    $viaName = $backup->manifestOf($good);
    brs_check(
        is_string($viaLink) === true && str_contains($viaLink, 'not in the backups folder') === true
        && is_array($viaName) === true && isset($viaName['tables']['tblTasks']) === true,
        'manifestOf(), which Inspect uses, refuses the link that leads outside and opens the real snapshot',
        brs_say([$viaLink, is_array($viaName) === true ? 'a manifest' : $viaName])
    );

    // --- The one test for a name sent by a browser.
    $odd = ['..', '.', '../', '../../x', $outside . '/a-good-snapshot', '%2e%2e%2fx', '..\\x', $good . "\0x", $good . "\n", $good . ' ',
            'aaa-note.txt', '', ['x' => 'y'], null, 12, $good . '/'];
    $let = [];
    foreach ($odd as $name) {
        if (DbBackup::isSnapshotName($name) === true) {
            $let[] = brs_say($name);
        }
    }
    brs_check($let === [], count($odd) . ' odd names (dots, paths, a zero byte, a line break at the end, a list, a number, nothing) all fail the name test', 'let through: ' . implode(', ', $let));
    brs_check(
        DbBackup::isSnapshotName($good) === true && DbBackup::isSnapshotName('kept-by-hand_2') === true,
        'and the portal\'s own names, and a plain name a person chose, pass it'
    );
    // The same for a TABLE name, which goes into SQL and into a file name.
    $let = [];
    foreach (["tblTasks\n", 'tblTasks ', 'tbl-Tasks', '../tblTasks', 'tblTasks;', '1tblTasks', '', ['tblTasks'], null] as $name) {
        if (DbBackup::isTableName($name) === true) {
            $let[] = brs_say($name);
        }
    }
    brs_check(
        $let === [] && DbBackup::isTableName('tblTasks') === true,
        'a table name ending in a line break, and eight other odd ones, fail the table-name test; a real table name passes',
        'let through: ' . implode(', ', $let)
    );
    $answer = $backup->restoreTable($taken['directory'], "tblTasks\n");
    brs_check($answer['success'] === false, 'and putting back a table named with a line break at the end is refused by the class itself', brs_say($answer));
    brs_checkSame($damaged, 'with nothing changed');

    // --- Delete removes one folder inside the backups folder and nothing else.
    file_put_contents($outside . '/precious.txt', 'must survive');
    symlink($outside, $root . '/link-to-outside');
    file_put_contents($root . '/.alert-state', 'a file the logger keeps here');
    file_put_contents($root . '/loose-note', 'a person\'s note');
    mkdir($root . '/upgrade-20200101-000000', 0750);
    file_put_contents($root . '/upgrade-20200101-000000/tblUsers.jsonl', "{}\n");
    symlink($outside, $root . '/upgrade-20200101-000000/link-inside');
    $outsideHolds = static fn (): array => array_values(array_diff((array) scandir($outside), ['.', '..']));
    $heldBefore   = $outsideHolds();

    brs_check($backup->deleteSnapshot('.') === false && $backup->deleteSnapshot('..') === false, 'Delete refuses the names "." and ".."');
    brs_check($backup->deleteSnapshot('loose-note') === false && is_file($root . '/loose-note') === true, 'Delete will not remove a loose file');
    brs_check(is_file($root . '/.alert-state') === true, 'the logger\'s file in the backups folder is still there');
    brs_check(
        $backup->deleteSnapshot('link-to-outside') === true && file_exists($root . '/link-to-outside') === false && is_link($root . '/link-to-outside') === false,
        'Delete of a LINK removes the link'
    );
    brs_check($outsideHolds() === $heldBefore && is_file($outside . '/precious.txt') === true, 'and every file in the folder it pointed at, outside the backups folder, is still there', brs_say($outsideHolds()));
    brs_check(
        $backup->deleteSnapshot('upgrade-20200101-000000') === true && is_dir($root . '/upgrade-20200101-000000') === false && $outsideHolds() === $heldBefore,
        'Delete of a folder holding a link removes the folder and the link, and still nothing outside'
    );
    brs_check(is_dir($root . '/' . $good) === true, 'and the good snapshot beside them is untouched');

    // --- A cell the safety net carried as bytes is turned back. Reached the
    //     only way it can be: a connection that is NOT utf8mb4 (here `binary`)
    //     reading a column kept in latin1, whose bytes are not valid UTF-8.
    brs_sql(
        'CREATE TABLE tblZzBrsLatin (id INT PRIMARY KEY, v VARCHAR(20) CHARACTER SET latin1 NOT NULL) ENGINE=InnoDB',
        "INSERT INTO tblZzBrsLatin VALUES (1, 'café'), (2, 'plain')"
    );
    $before = brs_fingerprint();
    $binary = brs_backup('p19-binary', brs_connect('', mysqli::class, 'binary'));
    $taken  = $binary->snapshot('proof 19, bytes that are not text');
    if (brs_check($taken['success'] === true, 'a snapshot is taken over a connection that hands text over as raw bytes', brs_say($taken)) === false) {
        return;
    }
    brs_check(
        str_contains((string) file_get_contents($taken['directory'] . '/tblZzBrsLatin.jsonl'), '{"b64":"' . base64_encode("caf\xE9") . '"}') === true,
        'the one cell that is not valid text was carried as bytes, marked',
        (string) file_get_contents($taken['directory'] . '/tblZzBrsLatin.jsonl')
    );
    brs_sql("UPDATE tblZzBrsLatin SET v = 'changed'");
    $answer = $binary->restoreTable($taken['directory'], 'tblZzBrsLatin');
    brs_check($answer['success'] === true, 'that table is put back over the same kind of connection', brs_say($answer));
    brs_checkSame($before, 'and the cell is the text it was (the marked bytes were turned back)');

    // --- A folder name that is already taken: the night the clocks go back,
    //     when 01:30:00 comes round twice. The names for this second and the
    //     next are taken first, as if by snapshots made an hour ago.
    $now      = time();
    $occupied = [$root . '/upgrade-' . date('Ymd-His', $now), $root . '/upgrade-' . date('Ymd-His', $now + 1)];
    // 🕰️ ONLY THE FOLDERS THIS BLOCK REALLY MAKES are checked for being left
    //    alone, and that is not a technicality — it is a flake this test had.
    //
    //    A snapshot taken a few lines earlier in this same proof can land in the
    //    very second `time()` has just returned, in which case `$occupied[0]` is
    //    that real snapshot's folder: `mkdir` is skipped, and the check then
    //    demanded that a folder full of 229 `.jsonl` files be empty. Measured on
    //    31 October 2026, where the earlier snapshot and this line fell in the
    //    same second; a slower machine simply never saw it, which is the worst
    //    way for a test to be wrong.
    //
    //    What the proof is really about is unchanged: `snapshot()` must not
    //    reuse a name that is already taken, whoever took it, and must not write
    //    into one. Both are still checked — the first by `notTaken`, the second
    //    by looking only at folders whose emptiness this block can vouch for.
    $weMade = [];
    foreach ($occupied as $dir) {
        if (is_dir($dir) === false) {
            mkdir($dir, 0750);
            $weMade[] = $dir;
        }
    }
    $taken    = $backup->snapshot('proof 19, a name already taken');
    $empty    = true;
    foreach ($weMade as $dir) {
        if (count(scandir($dir)) !== 2) {
            $empty = false;
        }
    }
    brs_check(
        $taken['success'] === true && in_array($taken['directory'], $occupied, true) === false
        && preg_match('/\Aupgrade-\d{8}-\d{6}\z/', basename((string) $taken['directory'])) === 1 && $empty === true,
        'a snapshot whose folder name is already taken waits for the next free second, keeps the same form of name, and leaves the folders that were there untouched',
        brs_say($taken)
    );
}

/** 20 — a large row that the database accepts by itself. */
function brs_proof20(): void
{
    $packet = (int) Brs::$writer->query('SELECT @@session.max_allowed_packet')->fetch_row()[0];
    // Sizes follow the server's own limit, so the proof means the same on any
    // server: fifteen rows that together stay under a quarter of the limit
    // (so none of them is sent yet), then one row that fits by itself but not
    // together with them.
    $small = intdiv($packet, 64);
    $large = intdiv($packet, 32) * 25;
    brs_check($packet >= 16 * 1048576 && 15 * $small + $large > $packet && $large < $packet, 'the server accepts messages of ' . round($packet / 1048576) . ' MB: fifteen rows of ' . round($small / 1048576, 1) . ' MB and one of ' . round($large / 1048576) . ' MB fit one at a time and not together');
    brs_sql('CREATE TABLE tblZzBrsBig (id INT PRIMARY KEY, body LONGBLOB NOT NULL) ENGINE=InnoDB');

    // --- FIRST, the other side of the limit: a row LARGER than the largest
    //     message the database takes is refused IN WORDS, BEFORE IT IS SENT.
    //     (It used to be sent. The database answers that by ending the
    //     connection, so all anyone saw was "MySQL server has gone away".)
    //     A row really that large would be 64 MB or more, so instead the
    //     connection is made to SAY its limit is 200,000 bytes (BrsOddDb) and
    //     the row is 300,000. The real database would take that row, which is
    //     the point: had the class sent it, these restores would succeed.
    brs_sql("INSERT INTO tblZzBrsBig VALUES (1, REPEAT('a', 1000)), (2, REPEAT('b', 300000))");
    $limited = brs_backup('p20-limit');
    $taken   = $limited->snapshot('proof 20, a row larger than the limit');
    brs_sql("UPDATE tblZzBrsBig SET body = 'changed after the snapshot' WHERE id = 1");
    // The independent reader cannot sort values this long, so this one table
    // is compared by length and checksum (as the rest of this proof does).
    $bigNow = static fn (): array => Brs::$reader->query('SELECT id, LENGTH(body), SHA2(body, 256) FROM tblZzBrsBig ORDER BY id')->fetch_all();
    $state  = [brs_fingerprint(['tblZzBrsBig']), $bigNow()];
    BrsOddDb::$packetSays = 200000;
    try {
        foreach (['the rehearsal' => true, 'the restore' => false, 'the one-table restore' => null] as $who => $dryRun) {
            $db     = brs_connect('', BrsOddDb::class);
            $answer = $dryRun === null
                ? brs_backup('p20-limit', $db)->restoreTable((string) $taken['directory'], 'tblZzBrsBig')
                : brs_backup('p20-limit', $db)->restoreAll((string) $taken['directory'], $dryRun);
            $open   = false;
            try {
                $open = (string) $db->query('SELECT 1')->fetch_row()[0] === '1';
            } catch (Throwable $e) {
                $open = false;
            }
            brs_check(
                $taken['success'] === true && $answer['success'] === false
                && str_contains((string) $answer['error'], 'tblZzBrsBig') === true
                && str_contains((string) $answer['error'], 'max_allowed_packet') === true
                && str_contains((string) $answer['error'], 'so the row was not sent') === true
                && str_contains((string) $answer['error'], 'What to change') === true,
                'a row larger than the largest message the database takes: ' . $who . ' is REFUSED before the row is sent, naming the table, the setting and what to change',
                brs_say($answer)
            );
            brs_check(
                ($answer['connection_closed'] ?? null) === false && $open === true,
                'and the connection is still open: the ordinary undo ran, so a page can put the portal back as it found it',
                brs_say($answer['connection_closed'] ?? 'no such key')
            );
        }
    } finally {
        BrsOddDb::$packetSays = 0;
    }
    brs_check(
        brs_differences($state[0], brs_fingerprint(['tblZzBrsBig'])) === '' && $bigNow() === $state[1],
        'and the database is exactly as it was after all three',
        brs_differences($state[0], brs_fingerprint(['tblZzBrsBig'])) . ' ' . brs_say(array_column($bigNow(), 1, 0))
    );
    $answer = $limited->restoreTable((string) $taken['directory'], 'tblZzBrsBig');
    brs_check($answer['success'] === true, 'on a connection that reports its true limit the very same snapshot goes back, so it was the measuring that refused it', brs_say($answer));
    brs_sql('DELETE FROM tblZzBrsBig');
    for ($i = 1; $i <= 15; $i++) {
        Brs::$writer->query('INSERT INTO tblZzBrsBig VALUES (' . $i . ", REPEAT('" . chr(96 + $i) . "', " . $small . '))');
    }
    Brs::$writer->query("INSERT INTO tblZzBrsBig VALUES (16, REPEAT('z', " . $large . '))');
    // The independent reader cannot sort or hex values this size, so this one
    // table is compared by length and checksum, worked out by the database.
    $sums   = static fn (): array => Brs::$reader->query('SELECT id, LENGTH(body), SHA2(body, 256) FROM tblZzBrsBig ORDER BY id')->fetch_all();
    $before = $sums();
    $rest   = brs_fingerprint(['tblZzBrsBig']);

    $root  = Brs::$root . '/p20';
    mkdir($root, 0750, true);
    // One row is held several times over while it is read and written (see
    // the class's header), so the three jobs get plenty of memory.
    $room  = ['-d', 'memory_limit=' . max(1024, (int) ceil($large / 1048576) * 10) . 'M'];
    $said  = static fn (array $child, ?array $result): string => $result === null ? 'no result. It printed: ' . substr(trim($child['errors'] . $child['seen']), 0, 400) : brs_say($result);

    $child = brs_startChild('snapshot', [$root], $room);
    $taken = brs_finishChild($child);
    if (brs_check(($taken['success'] ?? false) === true, 'a snapshot of the sixteen rows is taken', $said($child, $taken)) === false) {
        return;
    }
    $name = basename((string) $taken['directory']);
    brs_sql('DELETE FROM tblZzBrsBig WHERE id IN (3, 16)');

    $child     = brs_startChild('check', [$root, $name], $room);
    $rehearsal = brs_finishChild($child);
    brs_check(($rehearsal['success'] ?? false) === true, 'the rehearsal says it can be put back (the large row is sent by itself, after the rows that were waiting)', $said($child, $rehearsal));
    $child    = brs_startChild('restore', [$root, $name], $room);
    $restored = brs_finishChild($child);
    brs_check(($restored['success'] ?? false) === true, 'and the restore puts it back', $said($child, $restored));
    brs_check($sums() === $before, 'all sixteen rows are back, each the same length and with the same checksum', brs_say(array_column($sums(), 1, 0)));
    $now = brs_fingerprint(['tblZzBrsBig']);
    brs_check(brs_differences($rest, $now) === '', 'and every value of every other table is as it was', brs_differences($rest, $now));
}

/** 21 — a table the database cannot undo changes to is refused before anything is touched. */
function brs_proof21(): void
{
    brs_addSelfPointingRows();
    brs_sql(
        'CREATE TABLE tblZzBrsMyisam (id INT PRIMARY KEY, v VARCHAR(60) NOT NULL) ENGINE=MyISAM',
        "INSERT INTO tblZzBrsMyisam VALUES (1, 'saved'), (2, 'also saved')"
    );
    $engine = (string) Brs::$reader->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblZzBrsMyisam'")->fetch_row()[0];
    if (brs_check($engine === 'MyISAM', 'a scratch table kept by the MyISAM engine exists (the database cannot undo a change to one)', 'its engine is ' . $engine) === false) {
        return;
    }
    $backup = brs_backup('p21');
    $taken  = $backup->snapshot('proof 21');
    if (brs_check($taken['success'] === true, 'a snapshot is taken (reading such a table is harmless)', brs_say($taken)) === false) {
        return;
    }
    brs_damageSelfPointingRows();
    brs_sql("UPDATE tblZzBrsMyisam SET v = 'changed after the snapshot'");
    $state   = brs_fingerprint();
    $answers = [
        'the rehearsal'         => $backup->restoreAll($taken['directory'], true),
        'the restore'           => $backup->restoreAll($taken['directory'], false),
        'the one-table restore' => $backup->restoreTable($taken['directory'], 'tblZzBrsMyisam'),
    ];
    foreach ($answers as $who => $answer) {
        brs_check(
            $answer['success'] === false && str_contains((string) $answer['error'], 'tblZzBrsMyisam') === true
            && str_contains((string) $answer['error'], 'InnoDB') === true && str_contains((string) $answer['error'], 'Nothing has been changed') === true,
            $who . ' is REFUSED, naming the table and saying it must be InnoDB',
            brs_say($answer)
        );
    }
    brs_checkSame($state, 'and nothing was touched: not that table, and not one of the tables that would have been emptied before it');
}

/** 22 — tables that are not in the snapshot, and what putting it back does to them. */
function brs_proof22(): void
{
    brs_sql(
        'CREATE TABLE tblAaBrsParent (id INT PRIMARY KEY, label VARCHAR(60) NOT NULL) ENGINE=InnoDB',
        "INSERT INTO tblAaBrsParent VALUES (1, 'one'), (2, 'two'), (3, 'three')"
    );
    $backup = brs_backup('p22');
    $taken  = $backup->snapshot('proof 22');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    // Tables made AFTER the snapshot, as a later migration makes them. Three
    // point at a table that IS in it, with the three kinds of link. Two more:
    //   tblZaBrsOnward  points at one of those OUTSIDE tables, not at a table
    //                   in the snapshot, and its name sorts BEFORE that
    //                   table's. Outside tables have to be followed onward
    //                   until no new one turns up; a single pass in name
    //                   order meets this table before the one it hangs from
    //                   and leaves it out, though it loses two of its rows.
    //   tblZzBrsSelfOut points at a table in the snapshot AND at itself. When
    //                   its first row is deleted, the row that pointed at it
    //                   has that pointer emptied, which must be counted too.
    brs_sql(
        'CREATE TABLE tblZzBrsGone (id INT PRIMARY KEY, parentID INT NULL, CONSTRAINT fk_brs_gone FOREIGN KEY (parentID) REFERENCES tblAaBrsParent (id) ON DELETE CASCADE) ENGINE=InnoDB',
        'CREATE TABLE tblZzBrsLoose (id INT PRIMARY KEY, parentID INT NULL, CONSTRAINT fk_brs_loose FOREIGN KEY (parentID) REFERENCES tblAaBrsParent (id) ON DELETE SET NULL) ENGINE=InnoDB',
        'CREATE TABLE tblZzBrsKept (id INT PRIMARY KEY, label VARCHAR(60) NOT NULL) ENGINE=InnoDB',
        'INSERT INTO tblZzBrsGone VALUES (1, 1), (2, 3), (3, NULL)',
        'INSERT INTO tblZzBrsLoose VALUES (1, 1), (2, 2), (3, 3), (4, NULL)',
        "INSERT INTO tblZzBrsKept VALUES (1, 'not linked to anything')",
        'CREATE TABLE tblZaBrsOnward (id INT PRIMARY KEY, goneID INT NULL, CONSTRAINT fk_brs_onward FOREIGN KEY (goneID) REFERENCES tblZzBrsGone (id) ON DELETE CASCADE) ENGINE=InnoDB',
        'INSERT INTO tblZaBrsOnward VALUES (1, 1), (2, 2), (3, NULL), (4, 3)',
        'CREATE TABLE tblZzBrsSelfOut (id INT PRIMARY KEY, parentID INT NULL, upID INT NULL, '
        . 'CONSTRAINT fk_brs_selfout_parent FOREIGN KEY (parentID) REFERENCES tblAaBrsParent (id) ON DELETE CASCADE, '
        . 'CONSTRAINT fk_brs_selfout_up FOREIGN KEY (upID) REFERENCES tblZzBrsSelfOut (id) ON DELETE SET NULL) ENGINE=InnoDB',
        'INSERT INTO tblZzBrsSelfOut VALUES (1, 1, NULL), (2, NULL, 1), (3, NULL, 2)',
        "UPDATE tblAaBrsParent SET label = 'changed after the snapshot' WHERE id = 2"
    );
    $live   = brs_fingerprint();
    $expect = [
        'tblZaBrsOnward'  => ['rows_before' => 4, 'rows_after' => 2, 'pointers' => ['goneID' => ['before' => 3, 'after' => 1]]],
        'tblZzBrsGone'    => ['rows_before' => 3, 'rows_after' => 1, 'pointers' => ['parentID' => ['before' => 2, 'after' => 0]]],
        'tblZzBrsLoose'   => ['rows_before' => 4, 'rows_after' => 4, 'pointers' => ['parentID' => ['before' => 3, 'after' => 0]]],
        'tblZzBrsSelfOut' => ['rows_before' => 3, 'rows_after' => 2, 'pointers' => ['parentID' => ['before' => 1, 'after' => 0], 'upID' => ['before' => 2, 'after' => 1]]],
    ];
    foreach ([true => 'the rehearsal', false => 'the restore'] as $dryRun => $who) {
        $answer = $backup->restoreAll($taken['directory'], (bool) $dryRun);
        $words  = implode(' ', $answer['warnings'] ?? []);
        brs_check($answer['success'] === true, $who . ' says yes', brs_say($answer));
        brs_check(
            ($answer['other_tables_changed'] ?? null) === $expect,
            $who . ' counts what happens to the four linked tables that are NOT in the snapshot: rows gone from one, pointers emptied in another, '
            . 'two rows gone from the one reached only THROUGH an outside table, and in the one that points at itself both the row it lost and the pointer of its own that was emptied',
            brs_say($answer['other_tables_changed'] ?? 'no such count in the result')
        );
        brs_check(
            str_contains($words, 'NOT in this snapshot') === true && str_contains($words, 'tblZzBrsGone held 3 row(s)') === true
            && str_contains($words, 'in tblZzBrsLoose, 3 row(s) held a value in parentID') === true && str_contains($words, 'tblZzBrsKept') === false
            && str_contains($words, 'tblZaBrsOnward held 4 row(s)') === true
            && str_contains($words, 'in tblZzBrsSelfOut, 2 row(s) held a value in upID and 1') === true,
            'and says so in a warning that names all four tables and the numbers, and does not name the table nothing links',
            $words
        );
        if ((bool) $dryRun === true) {
            brs_checkSame($live, 'the rehearsal changed nothing, in those tables or any other');
        }
    }
    $rows = [
        Brs::$reader->query('SELECT id, parentID FROM tblZzBrsGone ORDER BY id')->fetch_all(),
        Brs::$reader->query('SELECT id, parentID FROM tblZzBrsLoose ORDER BY id')->fetch_all(),
        Brs::$reader->query('SELECT COUNT(*) FROM tblZzBrsKept')->fetch_row(),
        Brs::$reader->query('SELECT id, goneID FROM tblZaBrsOnward ORDER BY id')->fetch_all(),
        Brs::$reader->query('SELECT id, parentID, upID FROM tblZzBrsSelfOut ORDER BY id')->fetch_all(),
    ];
    brs_check(
        $rows === [[['3', null]], [['1', null], ['2', null], ['3', null], ['4', null]], ['1'], [['3', null], ['4', '3']], [['2', null, null], ['3', null, '2']]],
        'after the restore the tables hold exactly what was reported, and the table nothing links is untouched',
        brs_say($rows)
    );

    // A link whose rule is "refuse" stops the restore instead.
    brs_sql(
        'DROP TABLE tblZaBrsOnward',
        'DROP TABLE tblZzBrsGone',
        'CREATE TABLE tblZzBrsGone (id INT PRIMARY KEY, parentID INT NULL, CONSTRAINT fk_brs_gone FOREIGN KEY (parentID) REFERENCES tblAaBrsParent (id) ON DELETE RESTRICT) ENGINE=InnoDB',
        'INSERT INTO tblZzBrsGone VALUES (1, 1)'
    );
    $state  = brs_fingerprint();
    $answer = $backup->restoreAll($taken['directory'], false);
    brs_check($answer['success'] === false, 'when the outside table\'s link says "refuse", the restore is refused', brs_say($answer));
    brs_checkSame($state, 'and the database is exactly as it was');
}

/** 23 — an undo the database does not confirm. */
function brs_proof23(): void
{
    brs_addSelfPointingRows();
    $backup = brs_backup('p23');
    $taken  = $backup->snapshot('proof 23');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    $before = brs_fingerprint();
    $bad = dirname($taken['directory']) . '/planted-bad-row';
    brs_plantBadRow($taken['directory'], $bad);
    // And a copy whose tblTasks holds a title no column could take. tblTasks
    // is a table nothing else points at, so it can be put back on its own.
    $badTask = dirname($taken['directory']) . '/planted-bad-task';
    brs_copyFolder($taken['directory'], $badTask);
    $edited = str_replace('"Newer task"', '"' . str_repeat('x', 70000) . '"', (string) file_get_contents($badTask . '/tblTasks.jsonl'), $planted);
    file_put_contents($badTask . '/tblTasks.jsonl', $edited);
    brs_remanifest($badTask, 'tblTasks', hash('sha256', $edited));
    brs_check($planted === 1, 'a row the database must refuse was planted in two copies of the snapshot');
    brs_damageSelfPointingRows();
    $damaged = brs_fingerprint();
    // The database undoes a closed connection's work a moment after it closes.
    $settled = static fn (): bool => brs_waitFor(static fn (): bool => brs_differences($damaged, brs_fingerprint()) === '', 30);

    $cases = [
        'a rehearsal of a good snapshot'             => [$taken['directory'], true, null],
        'a restore that fails on a row'              => [$bad, false, null],
        'a rehearsal that fails on a row'            => [$bad, true, null],
        'a one-table restore that fails on a row'    => [$badTask, false, 'tblTasks'],
    ];
    foreach ($cases as $who => [$dir, $dryRun, $table]) {
        $db     = brs_connect('', BrsNoUndo::class);
        $class  = brs_backup('p23', $db);
        $answer = $table === null ? $class->restoreAll($dir, $dryRun) : $class->restoreTable($dir, $table);
        $closed = false;
        try {
            $db->query('SELECT 1');
        } catch (Throwable $e) {
            $closed = true;
        }
        brs_check(
            $answer['success'] === false && ($answer['connection_closed'] ?? null) === true
            && str_contains((string) $answer['error'], 'did not confirm') === true && str_contains((string) $answer['error'], 'closed') === true,
            $who . ', when the database does not confirm the undo: the result says so and says the connection was closed',
            brs_say($answer)
        );
        brs_check($closed === true, 'and the connection really is closed');
        brs_check($settled() === true, 'and the database is exactly as it was (closing the connection undid the work)', brs_differences($damaged, brs_fingerprint()));
    }

    // The ordinary case, for contrast: the undo IS confirmed, so the
    // connection stays open and usable.
    $db     = brs_connect();
    $answer = brs_backup('p23', $db)->restoreAll($bad, false);
    brs_check(
        $answer['success'] === false && $answer['connection_closed'] === false && (string) $db->query('SELECT 1')->fetch_row()[0] === '1'
        && str_contains((string) $answer['error'], 'everything has been put back as it was') === true,
        'a restore that fails on an ordinary connection confirms its undo, says "everything has been put back", and leaves the connection usable',
        brs_say($answer)
    );
    brs_checkSame($damaged, 'and the database is exactly as it was');

    // --- THE CONNECTION'S OWN SETTINGS CANNOT BE PUT BACK AFTERWARDS. A
    //     restore makes its session strict and puts it back when it ends. If
    //     the putting back fails, the connection would be handed back still
    //     strict, and whatever the page did next would run that way. So the
    //     class closes the connection and SAYS so, even when the restore
    //     itself worked. (It used to try once and say nothing.) The last case
    //     is a restore that works, so it is run last.
    $cases = [
        'a rehearsal of a good snapshot'          => [$taken['directory'], true, null, true, 'changed nothing', $damaged],
        'a restore that fails on a row'           => [$bad, false, null, false, 'everything has been put back as it was', $damaged],
        'a one-table restore that fails on a row' => [$badTask, false, 'tblTasks', false, 'left exactly as it was', $damaged],
        'a restore that WORKS'                    => [$taken['directory'], false, null, true, 'FINISHED and is permanent', $before],
    ];
    BrsOddDb::$failPutBack = true;
    try {
        foreach ($cases as $who => [$dir, $dryRun, $table, $succeeds, $alsoSays, $expected]) {
            $db     = brs_connect('', BrsOddDb::class);
            $answer = $table === null ? brs_backup('p23', $db)->restoreAll($dir, $dryRun) : brs_backup('p23', $db)->restoreTable($dir, $table);
            $closed = false;
            try {
                $db->query('SELECT 1');
            } catch (Throwable $e) {
                $closed = true;
            }
            $words = (string) $answer['error'] . ' ' . implode(' ', $answer['warnings'] ?? []) . ' ' . (string) ($answer['notice'] ?? '');
            brs_check(
                $answer['success'] === $succeeds && ($answer['connection_closed'] ?? null) === true
                && str_contains($words, 'could not be put back as they were, so the connection was closed') === true
                && str_contains($words, $alsoSays) === true,
                $who . ', when the connection\'s settings cannot be put back afterwards: the result says so, says the connection was closed, and still says truly how the work itself ended ("' . $alsoSays . '")',
                brs_say($answer)
            );
            brs_check($closed === true, 'and the connection really is closed, so nothing can run on it in the restore\'s own strictness');
            brs_check(
                brs_waitFor(static fn (): bool => brs_differences($expected, brs_fingerprint()) === '', 30) === true,
                $succeeds === true && $dryRun === false ? 'and every value of every table is as it was when the snapshot was taken: the restore did finish' : 'and the database is exactly as it was',
                brs_differences($expected, brs_fingerprint())
            );
        }
    } finally {
        BrsOddDb::$failPutBack = false;
    }
}

/** 24 — a value that is not on its column's list of choices. */
function brs_proof24(): void
{
    // As some shared hosts run: nothing is refused, values are "made to fit".
    $loose = static function (): mysqli {
        $db = brs_connect();
        $db->query("SET SESSION sql_mode = ''");
        return $db;
    };
    $newFolder = static fn (): bool => brs_waitFor(static fn (): bool => is_dir(Brs::$root . '/p24/upgrade-' . date('Ymd-His')) === false, 3);
    $manifest  = static fn (array $taken): array => (array) json_decode((string) file_get_contents($taken['directory'] . '/_manifest.json'), true);

    // Two tables with lists of choices. `f` has an EMPTY text as one of its
    // choices, and `s` is a SET: an empty text in either is a proper value,
    // and must never be counted.
    brs_sql(
        "CREATE TABLE tblZzBrsChoice (id INT PRIMARY KEY, e ENUM('a','b') NULL, f ENUM('','x') NULL, s SET('a','b') NULL) ENGINE=InnoDB",
        "CREATE TABLE tblZzBrsChoiceB (id INT PRIMARY KEY, kind ENUM('one','two') NOT NULL DEFAULT 'one') ENGINE=InnoDB",
        "INSERT INTO tblZzBrsChoice VALUES (1, 'a', '', ''), (2, 'b', 'x', 'a,b'), (3, NULL, NULL, NULL)",
        "INSERT INTO tblZzBrsChoiceB VALUES (1, 'one'), (2, 'two')"
    );

    // --- A database with NO such value: nothing is said.
    $class = brs_backup('p24', $loose());
    $clean = $class->snapshot('proof 24, nothing to report');
    brs_check(
        $clean['success'] === true && ($clean['warnings'] ?? null) === [] && ($clean['unlisted_values'] ?? null) === [],
        'a database with no such value: the snapshot is taken with no warning (an empty text that IS one of a column\'s choices, and an empty SET, are not counted)',
        brs_say($clean)
    );
    brs_check(($manifest($clean)['unlisted_values'] ?? null) === [], 'and its manifest records that it looked and found none', brs_say($manifest($clean)['unlisted_values'] ?? 'no such key'));

    // --- Two such values in one table and one in another, saved the only way
    //     they can be: by a connection set to accept anything.
    $writer = $loose();
    $writer->query("INSERT INTO tblZzBrsChoice VALUES (4, 'not on the list', 'x', 'a'), (5, 'nor is this', '', 'zzz')");
    $writer->query("INSERT INTO tblZzBrsChoiceB VALUES (3, 'three')");
    $stored = Brs::$reader->query('SELECT (SELECT COUNT(*) FROM tblZzBrsChoice WHERE e = 0), (SELECT COUNT(*) FROM tblZzBrsChoiceB WHERE kind = 0)')->fetch_row();
    if (brs_check($stored === ['2', '1'], 'three values that are not on their column\'s list are really in the database, in two tables', brs_say($stored)) === false) {
        return;
    }
    $found = [
        ['table' => 'tblZzBrsChoice', 'column' => 'e', 'cells' => 2],
        ['table' => 'tblZzBrsChoiceB', 'column' => 'kind', 'cells' => 1],
    ];
    $newFolder();
    $taken = $class->snapshot('proof 24, three values not on their lists');
    brs_check(
        $taken['success'] === true && ($taken['unlisted_values'] ?? null) === $found,
        'the snapshot is STILL TAKEN, and its result names each table and column and how many: tblZzBrsChoice.e 2, tblZzBrsChoiceB.kind 1 (and not the columns f or s)',
        brs_say($taken)
    );
    $words = (string) ($taken['warnings'][0] ?? '');
    brs_check(
        str_contains($words, 'CANNOT BE PUT BACK WHOLE') === true && str_contains($words, 'holds 3 value(s)') === true
        && str_contains($words, 'tblZzBrsChoice.e (2), tblZzBrsChoiceB.kind (1)') === true
        && str_contains($words, 'mend those rows in the live database') === true && str_contains($words, 'take a NEW snapshot') === true
        && str_contains($words, 'SELECT * FROM `tblZzBrsChoice` WHERE `e` = 0;') === true,
        'its warning says it cannot be put back whole, which values, and exactly what to do, with the statement that finds them',
        $words === '' ? 'no warning at all: ' . brs_say($taken) : $words
    );
    brs_check(($manifest($taken)['unlisted_values'] ?? null) === $found, 'the manifest holds the same list', brs_say($manifest($taken)['unlisted_values'] ?? 'no such key'));
    $newest = brs_ask($class, 'newestFinished');
    brs_check(
        is_array($newest) === true && ($newest['unlisted_values'] ?? null) === $found && DbBackup::unlistedWarning($newest['unlisted_values']) === $words,
        'and so does the newest finished snapshot as the health page reads it, giving the same sentence',
        brs_say($newest)
    );
    // The statement in the warning really does find the rows.
    $rows = Brs::$reader->query('SELECT id FROM `tblZzBrsChoice` WHERE `e` = 0 ORDER BY id')->fetch_all();
    brs_check($rows === [['4'], ['5']], 'the statement the warning gives finds exactly those rows', brs_say($rows));

    // The warning is TRUE: this snapshot cannot be put back whole, by anyone.
    $state = brs_fingerprint();
    foreach (['the rehearsal' => true, 'the restore' => false] as $who => $dryRun) {
        $answer = brs_backup('p24', $loose())->restoreAll((string) $taken['directory'], $dryRun);
        brs_check($answer['success'] === false && str_contains((string) $answer['error'], "'e'") === true, 'and the warning is true: ' . $who . ' of that snapshot is refused', brs_say($answer));
    }
    brs_checkSame($state, 'with the database exactly as it was');

    // A manifest is a file a person can edit: nothing odd in it reaches a page.
    $odd = ['unlisted_values' => [['table' => 'tblX; DROP', 'column' => 'e', 'cells' => 1], ['table' => 'tblX', 'column' => 'e', 'cells' => '<b>2</b>'],
                                  ['table' => 'tblX', 'column' => 'e', 'cells' => 0], 'text', ['table' => 'tblGood', 'column' => 'kind', 'cells' => 7]]];
    brs_check(
        DbBackup::unlistedIn($odd) === [['table' => 'tblGood', 'column' => 'kind', 'cells' => 7]] && DbBackup::unlistedIn([]) === [] && DbBackup::unlistedWarning([]) === '',
        'a manifest edited by hand: an entry not in the proper form is dropped, and a manifest with no such list (an older snapshot) gives no warning',
        brs_say(DbBackup::unlistedIn($odd))
    );

    // --- What the warning says to do: mend the live rows, take a NEW snapshot.
    brs_sql('UPDATE tblZzBrsChoice SET e = NULL WHERE e = 0', "UPDATE tblZzBrsChoiceB SET kind = 'one' WHERE kind = 0");
    $mended = brs_fingerprint();
    $newFolder();
    $again  = $class->snapshot('proof 24, after the rows were mended');
    brs_check(
        $again['success'] === true && ($again['warnings'] ?? null) === [] && ($manifest($again)['unlisted_values'] ?? null) === [],
        'after the rows are mended, a new snapshot carries no warning',
        brs_say($again)
    );
    brs_sql("UPDATE tblZzBrsChoice SET e = 'b', s = 'a'", 'DELETE FROM tblZzBrsChoiceB WHERE id > 1');
    $answer = brs_backup('p24', $loose())->restoreAll((string) $again['directory'], false);
    brs_check($answer['success'] === true, 'and it is put back, on a connection whose sql_mode is empty', brs_say($answer));
    brs_checkSame($mended, 'with every value of every table as it was when that snapshot was taken (the empty choice, the empty SET and the emptied cells included)');
}

// =============================================================================
// 🚦 The run
// =============================================================================

// Everything above is also used by tools/backup-page-selftest.php, which loads
// this file for its functions. The run below happens only when THIS file is
// the script being run.
if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}

$options = getopt('', ['only::', 'rows::', 'memory::', 'write-samples', 'child::'], $restIndex);

if (str_starts_with(brs_env('SELFTEST_DB_NAME', ''), 'selftest_') === false) {
    echo "REFUSED. Set SELFTEST_DB_NAME to a throwaway database whose name starts with selftest_\n";
    echo "(got '" . brs_env('SELFTEST_DB_NAME', '') . "'). This test adds rows, damages them and restores over every table,\n";
    echo "so it will only run against a database made for it. Nothing was run, and nothing is proved.\n";
    exit(2);
}

if (isset($options['child']) === true) {
    brs_runChild((string) $options['child'], array_slice($argv, $restIndex));
}

try {
    Brs::$writer = brs_connect();
    Brs::$reader = brs_connect('+00:00');
} catch (Throwable $e) {
    echo "REFUSED. Could not connect to the test database: " . $e->getMessage() . "\n";
    echo "Nothing was run, and nothing is proved.\n";
    exit(2);
}
Brs::$bigRows = isset($options['rows']) === true ? max(1000, (int) $options['rows']) : 60000;
Brs::$memory  = isset($options['memory']) === true ? (string) $options['memory'] : '32M';
Brs::$root    = rtrim(sys_get_temp_dir(), '/') . '/backup-restore-selftest-' . getmypid();
/** Run a migration file exactly as it is written, on the writer's connection. Throws on the first error. */
function brs_runMigration(string $file): void
{
    $writer = Brs::$writer;
    $writer->multi_query((string) file_get_contents(dirname(__DIR__) . '/web/_sql/' . $file));
    do {
        $result = $writer->store_result();
        if ($result instanceof mysqli_result) {
            $result->free();
        }
    } while ($writer->more_results() === true && $writer->next_result() === true);
}

/**
 * 25 — a snapshot taken BEFORE migration 217 goes back onto a database that
 * has run it (#604).
 *
 * Migration 217 removes a column (`tblEvents.eventTimezone`) and moves an
 * organisation's time zone out of a setting and into its own row. A snapshot
 * taken the day before still holds a value of the removed column for every
 * event, the old setting, and none of the migration's own traces. Put back
 * onto the upgraded database it used to be REFUSED ("Unknown column"), which
 * is no way back at the very moment one is needed. This proves the whole
 * journey: the snapshot goes back; every event keeps exactly what its own
 * `timezone` held, and the removed column's values are let go (an event whose
 * zone box had been emptied stays empty: the removed column held only its
 * default for it, and neither the restore nor the migration copies that in);
 * and when the upgrade then runs 217 again (its record went with the restore),
 * the organisation ends on the zone ITS pages were showing when the snapshot
 * was taken, not on a zone chosen since.
 *
 * It changes the shape of a table on the way, so it takes a snapshot of the
 * starting state first and puts THAT back at the end, whatever happened.
 */
function brs_proof25(): void
{
    $backup = brs_backup('p25');
    $start  = $backup->snapshot('proof 25, the starting state');
    if (brs_check($start['success'] === true, 'the starting state is saved, to be put back at the end', brs_say($start)) === false) {
        return;
    }
    $hasOldColumn = static fn (): bool => (int) Brs::$writer->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblEvents' AND COLUMN_NAME = 'eventTimezone'"
    )->fetch_row()[0] === 1;
    $zoneOf = static fn (int $event): string => (string) (Brs::$writer->query('SELECT timezone FROM tblEvents WHERE eventID = ' . $event)->fetch_row()[0] ?? '(no such event)');
    $org    = static fn (): string => (string) (Brs::$writer->query('SELECT timezone FROM tblSites WHERE siteID = 1')->fetch_row()[0] ?? '(empty)');
    $count  = static fn (string $where): int => (int) Brs::$writer->query('SELECT COUNT(*) FROM tblSettings WHERE ' . $where)->fetch_row()[0];

    try {
        // 1. An installation that has NOT run migration 217: the second zone
        //    column is there, the zone setting is there (and differs from the
        //    organisation's row), and the migration has left no trace.
        brs_sql(
            "ALTER TABLE tblEvents ADD COLUMN eventTimezone VARCHAR(64) NOT NULL DEFAULT 'Europe/London' COMMENT 'IANA timezone for event display (#238)'",
            "ALTER TABLE tblEvents MODIFY COLUMN timezone VARCHAR(50) NOT NULL DEFAULT 'Europe/London'",
            "DELETE FROM tblMigrations WHERE filename = '217_one_time_zone_answer.sql'",
            "DELETE FROM tblSettings WHERE settingKey = 'site.timezoneKeptAt'",
            "INSERT INTO tblSettings (settingID, siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (970901, NULL, 'site.timezone', 'Pacific/Auckland', 'UTC', 0)",
            "UPDATE tblSites SET timezone = 'UTC' WHERE siteID = 1",
            "INSERT INTO tblEvents (eventID, siteID, eventName, eventSlug, startDateTime, timezone, eventTimezone) VALUES "
            . "(970801, 1, 'The two columns agree', 'brs-zone-same', '2026-12-01 10:00:00', 'America/New_York', 'America/New_York'), "
            . "(970802, 1, 'Made in the portal', 'brs-zone-portal', '2026-12-02 10:00:00', 'Pacific/Auckland', 'Europe/London'), "
            . "(970803, 1, 'The zone box emptied on the old form', 'brs-zone-empty', '2026-12-03 10:00:00', '', 'Europe/London')"
        );
        $older = $backup->snapshot('proof 25, before migration 217');
        if (brs_check($older['success'] === true, 'a snapshot is taken on a database that has not run migration 217', brs_say($older)) === false) {
            return;
        }

        // 2. The upgrade.
        brs_runMigration('217_one_time_zone_answer.sql');
        brs_check(
            $hasOldColumn() === false && $org() === 'Pacific/Auckland' && $zoneOf(970803) === '',
            'migration 217 runs: the second column is gone, the organisation\'s row holds the zone its pages were showing, and the event whose zone box was emptied is left empty',
            'old column there: ' . json_encode($hasOldColumn()) . '; organisation: ' . $org() . '; the third event: ' . $zoneOf(970803)
        );

        // 3. Life goes on: a zone is chosen at Admin, Organisations, and events change.
        brs_sql("UPDATE tblSites SET timezone = 'Asia/Tokyo' WHERE siteID = 1", "UPDATE tblEvents SET timezone = 'UTC' WHERE eventID IN (970801, 970802, 970803)");

        // 4. The older snapshot is put back onto the upgraded database.
        $restored = $backup->restoreAll($older['directory'], false);
        brs_check($restored['success'] === true, 'the snapshot taken before the migration is put back onto the database that has run it (it used to be refused: "Unknown column")', brs_say($restored));
        brs_check(
            $zoneOf(970801) === 'America/New_York' && $zoneOf(970802) === 'Pacific/Auckland' && $zoneOf(970803) === '' && $hasOldColumn() === false,
            'every event has exactly what its own `timezone` held in the snapshot, the empty one included (the removed column\'s "Europe/London" is NOT put into it); the removed column is not brought back',
            json_encode([$zoneOf(970801), $zoneOf(970802), $zoneOf(970803)]) . '; old column there: ' . json_encode($hasOldColumn())
        );
        brs_check(
            $org() === 'UTC' && $count("settingKey = 'site.timezone' AND settingValue = 'Pacific/Auckland'") === 1 && $count("settingKey = 'site.timezoneKeptAt'") === 0,
            'the organisation\'s row, the old setting and the missing mark are all as the snapshot held them: a database that has not been through the migration',
            'organisation: ' . $org() . '; old setting rows: ' . $count("settingKey = 'site.timezone'") . '; mark rows: ' . $count("settingKey = 'site.timezoneKeptAt'")
        );

        // 5. The upgrade runs the migration again: its record went with the restore.
        brs_runMigration('217_one_time_zone_answer.sql');
        brs_check(
            $org() === 'Pacific/Auckland' && $count("settingKey = 'site.timezone'") === 0 && $count("settingKey = 'site.timezoneKeptAt' AND settingValue = 'organisation'") === 1,
            'and run again, the migration brings the restored organisation into line: the zone its pages were showing when the snapshot was taken, not the one chosen afterwards',
            'organisation: ' . $org() . '; old setting rows: ' . $count("settingKey = 'site.timezone'") . '; mark rows: ' . $count("settingKey = 'site.timezoneKeptAt'")
        );
    } finally {
        // Whatever happened: the table's shape as migration 217 leaves it, then the starting state.
        brs_runMigration('217_one_time_zone_answer.sql');
        $back = $backup->restoreAll($start['directory'], false);
        brs_check($back['success'] === true, 'the starting state is put back', brs_say($back));
    }
}

/**
 * 26 — the tables a ONE-table restore refuses by name (#X9, the owner's
 * decision of 26 October 2026).
 *
 * WHY THIS PROOF EXISTS. restoreTable() used to check two things about a table
 * and nothing else: that its NAME is shaped like an identifier, and that no
 * other table points at it. Neither can see what a table MEANS. An independent
 * check of the restore ran it and watched real damage:
 *
 *   • tblTotpBackupCodes put back on its own brought already-used sign-in
 *     codes back to life, and they stayed usable.
 *   • tblMigrations put back on its own made the portal believe an upgrade it
 *     had already done was still waiting, so the upgrade ran again over data
 *     it had already changed. The checker saw that delete a two-factor backup
 *     code made after the upgrade.
 *
 * WHAT IS CHECKED HERE, and why each check is not enough on its own:
 *   1. Each of them is refused, and the words name the table and the
 *      button to press instead.
 *   2. The refusal comes BEFORE anything is read or emptied. "Nothing
 *      changed" would NOT prove that by itself — the database undoes a
 *      failed restore, so a refusal placed after the emptying also leaves
 *      nothing changed. So the proof is that the SAME refusal comes back for
 *      a path that is not a snapshot at all: the guard cannot have read a
 *      file, let alone emptied a table. The row counts are checked too.
 *   3. Capital letters do not matter. Whether MySQL treats two names that
 *      differ only in capitals as one table is a server setting that differs
 *      between a shared host and a developer's machine.
 *   4. A table NOT on the list goes back exactly as before: the guard must
 *      not have narrowed the button it was built to keep.
 *   5. A WHOLE-database restore still puts every one of them back, exactly. That is
 *      the supported way, and the refusal above is worthless if the way out
 *      it recommends does not work.
 *   6. Every name on the list is a real table in this database. A typo in the
 *      constant would guard nothing at all and nothing else would notice.
 */
function brs_proof26(): void
{
    $backup = brs_backup('p26');

    // 🧱 A made-up account with two unused sign-in codes. No real person, and
    //    the "codes" are not codes: nothing here is ever hashed or printed.
    brs_sql(
        "INSERT INTO tblUsers (userID, emailAddress) VALUES (970031, 'brs-selftest@example.invalid')",
        "INSERT INTO tblTotpBackupCodes (codeID, userID, codeHash, isUsed) VALUES "
        . "(970031, 970031, 'not-a-real-hash-1', 0), (970032, 970031, 'not-a-real-hash-2', 0)",
        "INSERT INTO tblSettings (settingID, siteID, settingKey, settingValue, defaultValue, isSensitive, updatedAt) "
        . "VALUES (970030, NULL, 'brs.selftest.x9', 'as it was when the snapshot was taken', 'the default', 0, '2026-01-02 00:00:00')"
    );
    brs_addSelfPointingRows();
    $before = brs_fingerprint();

    $taken = $backup->snapshot('proof 26');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    $dir = (string) $taken['directory'];

    // 📋 The list itself: exactly these four tables, each with its own words,
    //    and each name a table this database really has. A name misspelt in
    //    the constant would guard nothing, and nothing else here would notice.
    //
    //    WRITTEN OUT RATHER THAN COUNTED, on purpose. `count($list) === 4`
    //    would pass on a list with the wrong four names in it, and a check that
    //    reads the names from the constant it is testing proves only that the
    //    constant agrees with itself. `tblRestoreHeldRows` joined for #697: the
    //    holding table records what has already happened, so a one-table
    //    restore of it throws away every row still waiting.
    $list = DbBackup::WHOLE_DATABASE_ONLY;
    brs_check(
        // #1064 round 6: the two merge tables joined (a one-table restore of
        // either forgets merges, and a merged-away account could be reopened).
        array_keys($list) === ['tblMigrations', 'tblTotpBackupCodes', 'tblSettings', 'tblRestoreHeldRows',
            'tblAccountMergeSide', 'tblAccountMergeRequest', 'tblTrustedDevices', 'tblRememberedSignIn'],
        'the list of tables that may only go back with the whole database is exactly the eight it should be (D-286 added tblRememberedSignIn, #1269 tblTrustedDevices)',
        brs_say(array_keys($list))
    );
    // The tables this database really has, asked for ONCE and compared in PHP:
    // no name is ever put into a statement, so there is nothing to escape.
    $real = array_column(Brs::$writer->query('SHOW TABLES')->fetch_all(), 0);
    $missing  = [];
    $wordless = [];
    foreach ($list as $table => $why) {
        if (in_array((string) $table, $real, true) === false) {
            $missing[] = (string) $table;
        }
        if (trim((string) $why) === '') {
            $wordless[] = (string) $table;
        }
    }
    brs_check($missing === [], 'every name on the list is a real table in this database (a typo would guard nothing)', brs_say($missing));
    brs_check($wordless === [], 'and each has its own sentence saying why, so the refusal is not vague', brs_say($wordless));

    // 🧨 Damage of exactly the kind the checker found: the codes are spent,
    //    a setting is changed, and the record of an upgrade is removed.
    brs_sql(
        "UPDATE tblTotpBackupCodes SET isUsed = 1, usedAt = '2026-10-26 09:00:00' WHERE userID = 970031",
        "UPDATE tblSettings SET settingValue = 'changed after the snapshot' WHERE settingID = 970030",
        "DELETE FROM tblMigrations WHERE filename = '217_one_time_zone_answer.sql'"
    );
    $damaged  = brs_fingerprint();
    $spentNow = static fn (): int => (int) Brs::$writer->query('SELECT COUNT(*) FROM tblTotpBackupCodes WHERE userID = 970031 AND isUsed = 1')->fetch_row()[0];
    brs_check($spentNow() === 2, 'both sign-in codes are now spent, and a setting and an upgrade record have been changed', 'spent: ' . $spentNow());

    // 1 & 2. Each table is refused, in words, and nothing is touched.
    $notASnapshot = Brs::$root . '/p26/not-a-snapshot-at-all';
    mkdir($notASnapshot, 0750, true);
    foreach (array_keys($list) as $table) {
        $rowsBefore = (int) Brs::$writer->query('SELECT COUNT(*) FROM `' . $table . '`')->fetch_row()[0];
        $answer     = $backup->restoreTable($dir, (string) $table);
        brs_check(
            $answer['success'] === false
            && str_contains((string) ($answer['error'] ?? ''), $table . ' cannot be put back on its own') === true
            && str_contains((string) ($answer['error'] ?? ''), 'Restore ALL tables') === true
            && str_contains((string) ($answer['error'] ?? ''), 'Nothing has been changed') === true,
            $table . ' on its own is refused, and the words name the table, the button to press instead, and say nothing was changed',
            brs_say($answer)
        );
        brs_check(
            (int) ($answer['rows_restored'] ?? -1) === 0
            && (int) Brs::$writer->query('SELECT COUNT(*) FROM `' . $table . '`')->fetch_row()[0] === $rowsBefore,
            'and ' . $table . ' still holds every row it held',
            brs_say($answer)
        );
        // The decisive one: a path that is no snapshot. If the guard sat lower
        // down, the answer would be about the missing manifest instead, which
        // would mean the snapshot had been opened before the table was judged.
        $answer = $backup->restoreTable($notASnapshot, (string) $table);
        brs_check(
            $answer['success'] === false
            && str_contains((string) ($answer['error'] ?? ''), $table . ' cannot be put back on its own') === true,
            'asked with a path that is not a snapshot at all, ' . $table . ' is refused for WHAT IT IS, not for the missing file: so the guard runs before anything is read or emptied',
            brs_say($answer)
        );
    }
    brs_checkSame($damaged, 'after all those refusals the database is exactly as the damage left it');
    brs_check($spentNow() === 2, 'the two spent sign-in codes are still spent: no code was brought back to life', 'spent: ' . $spentNow());

    // 3. Capital letters.
    foreach (['tblmigrations', 'TBLTOTPBACKUPCODES', 'TblSettings'] as $oddly) {
        $answer = $backup->restoreTable($dir, $oddly);
        brs_check(
            $answer['success'] === false && str_contains((string) ($answer['error'] ?? ''), 'cannot be put back on its own') === true,
            'written as "' . $oddly . '" it is refused just the same (whether capitals matter is a server setting, so being stricter than the server is the safe side)',
            brs_say($answer)
        );
    }
    brs_check(DbBackup::isWholeDatabaseOnly(['tblSettings']) === false, 'a list sent in place of a name is not mistaken for one of them (a browser can send table[]=x)');
    brs_check(DbBackup::isWholeDatabaseOnly('tblTasks') === false, 'and an ordinary table is not on the list');

    // 4. A table that is NOT on the list still goes back, exactly as before.
    brs_damageSelfPointingRows();
    $answer = $backup->restoreTable($dir, 'tblTasks');
    brs_check($answer['success'] === true, 'a table that is NOT on the list still goes back on its own, self-pointing rows and all', brs_say($answer));
    $now = brs_fingerprint();
    brs_check(($now['tblTasks'] ?? '') === ($before['tblTasks'] ?? ''), 'and tblTasks is exactly as it was', 'tblTasks differs');

    // 5. The whole-database restore, the way out the refusal recommends, still
    //    puts every one of them back exactly. Without this the refusal would be
    //    a dead end rather than a redirection.
    $whole = $backup->restoreAll($dir, false);
    brs_check($whole['success'] === true, 'the WHOLE-database restore still runs', brs_say($whole));
    brs_checkSame($before, 'and every value of every table is as it was when the snapshot was taken, every refused table included');
    brs_check(
        $spentNow() === 0
        && (string) Brs::$writer->query('SELECT settingValue FROM tblSettings WHERE settingID = 970030')->fetch_row()[0] === 'as it was when the snapshot was taken'
        && (int) Brs::$writer->query("SELECT COUNT(*) FROM tblMigrations WHERE filename = '217_one_time_zone_answer.sql'")->fetch_row()[0] === 1,
        'named one by one: the sign-in codes, the setting and the upgrade record are all back as the snapshot held them',
        'spent: ' . $spentNow()
    );
}

/**
 * 27 — the rows a restore cannot put back are KEPT, not lost (#694).
 *
 * WHAT GOES WRONG WITHOUT IT. An old-form snapshot does not say it covers the
 * whole database, so `restoreAll()` deliberately holds back `tblSettings` and
 * `tblTotpBackupCodes`. It still replaces `tblSites` and `tblUsers`, which are
 * their parents with `ON DELETE CASCADE` — so the cascade deletes those child
 * rows and nothing puts them back. Proof 6 already shows that happening and
 * mends it by hand. This proof is about the rows being KEPT instead.
 *
 * WHAT THIS PROOF CANNOT SHOW, said plainly rather than left to be assumed:
 *
 *   - `DbBackup::CASCADE_RESCUE_MAX_ROWS` (20,000). Reaching it needs more than
 *     twenty thousand rows in one of these two tables, which this harness does
 *     not build and which would make this proof minutes long. The ceiling's
 *     code path — hold NOTHING and say how many there were — is therefore
 *     unexercised. Whoever changes it should know that.
 *   - Two administrators pressing "Put them back" at the same moment, and the
 *     `-2` answer `discardHeldRows()` gives when the database refuses. Both
 *     need two connections racing on a row lock for fifty seconds.
 *
 *   The `canKeep === false` sentences USED to be on this list by omission —
 *   nothing reached any of the four. Section G reaches them now, by renaming the
 *   holding table out of the way.
 */
function brs_proof27(): void
{
    $backup = brs_backup('p27');

    // 🧱 One made-up organisation with a setting of its own, and TWO made-up
    //    accounts with sign-in codes. No real person; the "codes" are not
    //    codes and are never hashed, printed or compared.
    //
    //    TWO accounts on purpose: it is what makes the mixed case below
    //    possible — one row that can go back and one that cannot, in the SAME
    //    call. That is the case the first version of putHeldRowsBack() got
    //    wrong, marking every row as put back the moment one succeeded.
    brs_sql(
        "INSERT INTO tblSites (siteID, siteName, siteKey, timezone) VALUES (970940, 'Proof 27 organisation', 'brs-p27', 'Europe/London')",
        "INSERT INTO tblSettings (settingID, siteID, settingKey, settingValue, defaultValue, isSensitive, updatedAt) "
        . "VALUES (970941, 970940, 'org.address.line1', 'The organisation''s own address', '', 0, '2026-01-02 00:00:00')",
        "INSERT INTO tblUsers (userID, emailAddress) VALUES (970940, 'brs-p27-a@example.invalid'), (970941, 'brs-p27-b@example.invalid')",
        "INSERT INTO tblTotpBackupCodes (codeID, userID, codeHash, isUsed) VALUES "
        . "(970940, 970940, 'not-a-real-hash-a1', 0), (970941, 970940, 'not-a-real-hash-a2', 0), "
        . "(970942, 970941, 'not-a-real-hash-b1', 0)"
    );
    $before      = brs_fingerprint();
    $heldBackWas = brs_savedHeldBack();

    // ⏱️ EVERYTHING BELOW HAPPENS IN A LATER SECOND THAN THE ROWS ABOVE WERE
    //    WRITTEN, on purpose (#912). Every table the INSERTs above write to carries
    //    a column the database stamps for itself — `tblSites.createdAt` and
    //    `tblSites.updatedAt` (the second stamped again on every UPDATE),
    //    `tblSettings.updatedAt`, `tblUsers.createdAt` and
    //    `tblTotpBackupCodes.createdAt`, read from information_schema rather
    //    than remembered — and a restore or put-back that let one be stamped
    //    again would only differ
    //    from the original when the run crossed a second — which made the
    //    decisive comparison in section D pass or fail on timing. With this it
    //    is decided by the code, every run.
    brs_check(brs_waitForTheNextSecond(), 'the database\'s clock has moved on a second since these rows were written, so any column the database stamps for itself would now show a different value');

    // Counters asked of the database every time, never remembered.
    $settingRows = static fn (): int => (int) Brs::$writer->query('SELECT COUNT(*) FROM tblSettings WHERE settingID = 970941')->fetch_row()[0];
    $codeRows    = static fn (): int => (int) Brs::$writer->query('SELECT COUNT(*) FROM tblTotpBackupCodes WHERE codeID >= 970940')->fetch_row()[0];
    $waiting     = static fn (): int => (int) Brs::$writer->query('SELECT COUNT(*) FROM tblRestoreHeldRows WHERE putBackAtUtc IS NULL')->fetch_row()[0];
    $putBackMark = static fn (): int => (int) Brs::$writer->query('SELECT COUNT(*) FROM tblRestoreHeldRows WHERE putBackAtUtc IS NOT NULL')->fetch_row()[0];

    // 🔢 HOW MANY PER-ORGANISATION SETTINGS ROWS THERE ARE IS ASKED, NEVER
    //    TYPED. Migration 231 (#677) used to give a fresh install one (the
    //    seeded 'GB' country, copied down), which is the change #690 showed had
    //    quietly broken two tests that had hard-coded "none"; since #942 the
    //    country is seeded empty and a fresh install has none. The count comes
    //    from the database as it stands, so this cannot go stale either way;
    //    `>= 1` holds because this proof added one of its own.
    $orgSettings = (int) Brs::$writer->query('SELECT COUNT(*) FROM tblSettings WHERE siteID IS NOT NULL')->fetch_row()[0];
    brs_check($settingRows() === 1 && $codeRows() === 3 && $waiting() === 0 && $orgSettings >= 1,
        'the world starts with ' . $orgSettings . ' per-organisation setting(s) (this proof added one of them), three sign-in codes and nothing being kept',
        'setting: ' . $settingRows() . ', codes: ' . $codeRows() . ', waiting: ' . $waiting() . ', org settings: ' . $orgSettings);

    $old = Brs::$root . '/p27/upgrade-20260901-120000';
    brs_legacySnapshot(brs_connect(), $old);
    brs_check(
        isset(json_decode((string) file_get_contents($old . '/_manifest.json'), true)['format']) === false,
        'an old-form snapshot is written — the form that does not say it covers the whole database'
    );

    // ---------------------------------------------------------------------
    // A. The rehearsal keeps NOTHING and says what WOULD happen.
    // ---------------------------------------------------------------------
    $rehearsal = $backup->restoreAll($old, true);
    brs_check($rehearsal['success'] === true, 'the rehearsal accepts the old-form snapshot', brs_say($rehearsal));
    $rehearsalSaid = implode(' ', (array) ($rehearsal['warnings'] ?? []));
    brs_check(
        $waiting() === 0 && $putBackMark() === 0,
        'the rehearsal kept nothing: a check must change nothing, this table included',
        'waiting: ' . $waiting() . ', marked: ' . $putBackMark()
    );
    brs_check(
        stripos($rehearsalSaid, 'would be kept on the Backup page') !== false
        && stripos($rehearsalSaid, 'would be removed') !== false,
        'and it says in the future tense what a real restore WOULD lose and WOULD keep',
        $rehearsalSaid
    );
    // ⏳ EVERY CLAUSE OF IT, not just the first. The middle sentence read "This
    //    restore does not put X back, so nothing REPLACED them" in both
    //    branches, so a rehearsal — which changes nothing, and which somebody
    //    runs to find out what WOULD happen — stated as fact that rows had been
    //    removed and not replaced. Caught by printing the assembled sentence,
    //    not by any check; this is that check.
    brs_check(
        stripos($rehearsalSaid, 'nothing replaced') === false
        && stripos($rehearsalSaid, 'did not put') === false
        && stripos($rehearsalSaid, 'would not put tblSettings back') !== false
        && stripos($rehearsalSaid, 'nothing would replace') !== false,
        'and NO clause of the rehearsal\'s answer is in the past tense: a check that changes nothing must not say rows were removed',
        $rehearsalSaid
    );
    brs_checkSame($before, 'and the database is untouched by the rehearsal');

    // ---------------------------------------------------------------------
    // B. The real restore: the cascade still takes them, and they are KEPT.
    // ---------------------------------------------------------------------
    $restored = $backup->restoreAll($old, false);
    brs_check($restored['success'] === true, 'the old-form snapshot is put back', brs_say($restored));
    brs_check(
        $settingRows() === 0 && $codeRows() === 0,
        'the cascade really did take every one of those four rows out of the two held-back tables — so this proof has something to prove',
        'setting: ' . $settingRows() . ', codes: ' . $codeRows()
    );
    brs_check(
        $waiting() === $orgSettings + 3,
        'and every one of them is being kept instead of lost (' . ($orgSettings + 3) . ')',
        'waiting: ' . $waiting()
    );
    $said = implode(' ', (array) ($restored['warnings'] ?? []));
    brs_check(
        stripos($said, $orgSettings . ' ' . DbBackup::CASCADE_RESCUE['tblSettings']['describe']) !== false
        && stripos($said, '3 ' . DbBackup::CASCADE_RESCUE['tblTotpBackupCodes']['describe']) !== false,
        'the warning names WHAT went, in plain words and with a count, rather than only naming the table it came out of',
        $said
    );
    brs_check(
        stripos($said, 'being kept for you on the Backup page') !== false
        && stripos($said, 'Nothing removes') !== false
        && stripos($said, 'on a timer') !== false,
        'and it says where they are and that nothing will quietly delete them',
        $said
    );
    // 🚫 AND IT MUST NOT SAY THE SNAPSHOT DOES NOT COVER THE TABLE. It said
    //    exactly that at first, and for an OLD-FORM snapshot it is FALSE: the
    //    table IS in the snapshot, which is why it could be held back at all.
    //    The same answer already says "tblSettings ... left exactly as they
    //    are", so the two sentences contradicted each other, and the false one
    //    told an administrator mid-recovery their settings were not in their
    //    backup. Nothing held this wording until the independent check.
    brs_check(
        stripos($said, 'does not cover tblSettings') === false
        && stripos($said, 'This restore did not put tblSettings back') !== false,
        'and it says the RESTORE did not put the table back, never that the SNAPSHOT does not contain it — which for an old-form snapshot is false, because a table has to be IN it to be held back',
        $said
    );
    brs_check(
        stripos($said, 'tblSettings') !== false
        && stripos($said, 'were left exactly as they are') !== false,
        'and the older sentence saying those tables were left alone is still in the same answer, which is what made the false one a contradiction',
        $said
    );

    // What the Backup page reads. Compared against the rows themselves, so a
    // method that answered a plausible-looking list of the wrong rows fails.
    $listed = $backup->rowsWaitingToBePutBack();
    brs_check(count($listed) === $orgSettings + 3, 'the list the Backup page draws holds every one of them', brs_say(count($listed)));
    $byTable = [];
    foreach ($listed as $one) {
        $byTable[$one['tableName']][] = $one;
    }
    $settingOrgs = array_map(static fn (array $r): ?int => $r['siteID'], $byTable['tblSettings'] ?? []);
    $settingPeople = array_map(static fn (array $r): ?int => $r['userID'], $byTable['tblSettings'] ?? []);
    brs_check(
        count($settingOrgs) === $orgSettings
        && in_array(970940, $settingOrgs, true) === true
        && in_array(null, $settingOrgs, true) === false
        && array_unique($settingPeople) === [null],
        'every settings row is listed under an organisation and under nobody, this proof\'s own among them, so the page can say whose it was',
        brs_say($byTable['tblSettings'] ?? [])
    );
    $codeOwners = array_map(static fn (array $r): ?int => $r['userID'], $byTable['tblTotpBackupCodes'] ?? []);
    sort($codeOwners);
    brs_check(
        $codeOwners === [970940, 970940, 970941],
        'and each sign-in code is listed under the person it belonged to, which is what lets erasure reach it',
        brs_say($codeOwners)
    );
    // 🏷️ What the page may show out of a row: what it IS, never what it says.
    //    `describe` CANNOT be exact here — the rescue takes every
    //    per-organisation settings row whatever its key — so the key is lifted
    //    out and the JSON is not returned at all.
    $settingNames = array_map(static fn (array $r): string => $r['names'], $byTable['tblSettings'] ?? []);
    brs_check(
        in_array('org.address.line1', $settingNames, true) === true
        && in_array('', $settingNames, true) === false,
        'every kept settings row says WHICH setting it is, by key',
        brs_say($settingNames)
    );
    brs_check(
        array_unique(array_map(static fn (array $r): string => $r['names'], $byTable['tblTotpBackupCodes'] ?? [])) === [''],
        'and a kept sign-in code says nothing at all beyond its count: every column of that table is either the hash or the person, so there is nothing showable in it',
        brs_say($byTable['tblTotpBackupCodes'] ?? [])
    );
    brs_check(
        ($byTable['tblSettings'] ?? []) !== []
        && array_key_exists('rowJson', $byTable['tblSettings'][0]) === false,
        'and the stored row itself is NOT handed to the caller, so no page can print a stored value by accident '
        . '(the first clause is there because asking about row [0] of an EMPTY group passes vacuously)',
        brs_say(array_keys($byTable['tblSettings'][0] ?? []))
    );
    brs_check(
        ($byTable['tblSettings'][0]['snapshotName'] ?? '') === basename($old)
        && ($byTable['tblSettings'][0]['describe'] ?? '') === (DbBackup::CASCADE_RESCUE['tblSettings']['describe'] ?? 'x'),
        'each row says which snapshot was being put back, and its words come from the constant rather than from the stored row',
        brs_say($byTable['tblSettings'][0] ?? [])
    );

    // ---------------------------------------------------------------------
    // C. THE MIXED CASE. One row can go back and one cannot, in one call.
    //    This is the check that fails if putHeldRowsBack() ever marks rows by
    //    "did any succeed" rather than "did THIS one".
    // ---------------------------------------------------------------------
    // 🧷 THE ACCOUNT IS KEPT WHOLE AND PUT BACK COLUMN BY COLUMN (#912).
    //    `tblUsers.createdAt` is `DEFAULT CURRENT_TIMESTAMP`, and this used to
    //    put the account back by id and e-mail address alone — so the database
    //    gave it a NEW created date, and section D's comparison failed whenever
    //    the run crossed a second between the row's first INSERT and this one.
    //    That is the TEST changing a value, not the restore: measured, the one
    //    difference was column `createdAt` of row userID=970941 and nothing
    //    else, while 970940 — restored by the very same restore — was exact.
    //    It is copied from the table AS IT STANDS NOW, after the restore, and
    //    never from before it: copying the earlier row would paper over a
    //    restore that had got this row wrong. tools/backup-page-selftest.php
    //    met the same trap in its own section P and does the same.
    $accountB = Brs::$writer->query('SELECT * FROM tblUsers WHERE userID = 970941')->fetch_assoc();
    brs_sql('DELETE FROM tblUsers WHERE userID = 970941');
    $mixed = $backup->putHeldRowsBack('tblTotpBackupCodes');
    brs_check(
        $mixed['success'] === true && $mixed['put_back'] === 2 && $mixed['still_missing'] === 1,
        'with one of the two accounts missing, two codes go back and one is reported as unable to',
        brs_say($mixed)
    );
    $stillWaiting = Brs::$writer->query(
        'SELECT userID FROM tblRestoreHeldRows WHERE tableName = \'tblTotpBackupCodes\' AND putBackAtUtc IS NULL'
    )->fetch_all();
    brs_check(
        count($stillWaiting) === 1 && (int) $stillWaiting[0][0] === 970941,
        'and the ONE row still waiting is the one that could not go back — not "all of them" and not "none of them"',
        brs_say($stillWaiting)
    );
    brs_check($codeRows() === 2, 'the two that went back are really in the table again', 'codes: ' . $codeRows());

    // Now give the missing account back — every column as it was, created date
    // included (see the note above the DELETE) — and ask again.
    $names  = array_keys($accountB);
    $insert = Brs::$writer->prepare(
        'INSERT INTO tblUsers (`' . implode('`, `', $names) . '`) VALUES ('
        . implode(', ', array_fill(0, count($names), '?')) . ')'
    );
    $values = array_values($accountB);
    $insert->bind_param(str_repeat('s', count($values)), ...$values);
    $insert->execute();
    $insert->close();
    $second = $backup->putHeldRowsBack('tblTotpBackupCodes');
    brs_check(
        $second['success'] === true && $second['put_back'] === 1 && $second['still_missing'] === 0,
        'once the account is back, the row that was waiting goes back too — trying again costs nothing and loses nothing',
        brs_say($second)
    );
    $third = $backup->putHeldRowsBack('tblTotpBackupCodes');
    brs_check(
        $third['success'] === true && $third['put_back'] === 0 && $third['still_missing'] === 0,
        'and asking a third time writes nothing: a row put back is not offered again, so no code is ever duplicated',
        brs_say($third)
    );

    // ---------------------------------------------------------------------
    // D. The settings row, and the whole database back to the row.
    // ---------------------------------------------------------------------
    $settings = $backup->putHeldRowsBack('tblSettings');
    brs_check(
        $settings['success'] === true && $settings['put_back'] === $orgSettings && $settings['still_missing'] === 0,
        'every per-organisation settings row goes back (' . $orgSettings . ')',
        brs_say($settings)
    );
    brs_check(
        $waiting() === 0 && $putBackMark() === $orgSettings + 3,
        'nothing is left waiting, and every one is marked as put back rather than deleted — the record of what happened survives',
        'waiting: ' . $waiting() . ', marked: ' . $putBackMark()
    );
    // 🔒 AND THE COPY IS GONE, which is the half that matters for privacy.
    //    Nothing anywhere deletes a marked row — discardHeldRows() takes only
    //    waiting ones and the page lists only waiting ones — so if the copy
    //    stayed, a hash of somebody's sign-in code and a stored setting value
    //    would sit here for ever and travel into every later snapshot and
    //    off-site copy. The record of WHAT HAPPENED is every other column, and
    //    those are checked still to be there: emptying the whole row would
    //    destroy the audit trail instead.
    $marked = Brs::$writer->query(
        'SELECT COUNT(*) AS total, COUNT(rowJson) AS withCopy, COUNT(tableName) AS named, '
        . 'COUNT(snapshotName) AS fromWhere, COUNT(heldAtUtc) AS whenHeld '
        . 'FROM tblRestoreHeldRows WHERE putBackAtUtc IS NOT NULL'
    )->fetch_assoc();
    brs_check(
        (int) $marked['withCopy'] === 0
        && (int) $marked['named'] === $orgSettings + 3
        && (int) $marked['fromWhere'] === $orgSettings + 3
        && (int) $marked['whenHeld'] === $orgSettings + 3,
        'and every put-back row has had its COPY of the data emptied while keeping the record — which table, from which snapshot, when — because nothing ever deletes a marked row',
        brs_say($marked)
    );
    // 🎯 THE DECISIVE CHECK, AND IT HAS ALREADY EARNED ITS KEEP. Not "a row
    //    with the right id exists" but every value of every table exactly as it
    //    was before the restore. It caught putHeldRowsBack() leaving
    //    `updatedAt` out of its INSERT and letting MySQL re-stamp it: the row
    //    was back, with the right key and the right value, and its "last
    //    changed" date was the moment of the put-back. Every weaker check
    //    passed. Do not reduce this to a row-exists test.
    brs_sql('DELETE FROM tblRestoreHeldRows');
    brs_checkSame($before, 'and every value of every table is exactly as it was before the restore, these four rows included');

    // ---------------------------------------------------------------------
    // E. A table this portal does not keep rows for, and discarding.
    // ---------------------------------------------------------------------
    $notKept = $backup->putHeldRowsBack('tblEvents');
    brs_check(
        $notKept['success'] === false && stripos((string) ($notKept['error'] ?? ''), 'does not keep rows for') !== false,
        'a table that is not on DbBackup::CASCADE_RESCUE is refused by name: that allow-list is what makes the name safe to put in a statement at all',
        brs_say($notKept)
    );
    brs_check(
        $backup->discardHeldRows('tblEvents') === -1,
        'and discarding answers -1 for it, NOT 0: the page has to tell "this portal keeps no rows for that table" from "none was waiting", or it says "0 kept row(s) for tblEvents discarded. They cannot be recovered." about a table it never kept anything for',
        brs_say($backup->discardHeldRows('tblEvents'))
    );
    // 🚫 NO `>= 0` CHECK HERE. One was written, reading "a real table answers 0
    //    or more, so -1 and -2 can never be mistaken for a count" — and
    //    `discardHeldRows()` ends `return max(0, $gone)`, so it is true in every
    //    reachable state, broken code included, and tests none of what its name
    //    claims. It is the SAME shape deleted forty lines below with the reason
    //    attached; the lesson was written down and the neighbouring instance
    //    left. What -1 means is pinned by the check above, and the -2 path is
    //    not exercised by this proof at all: reaching it needs two connections
    //    racing on a lock for fifty seconds. Said, rather than papered over
    //    with an assertion that cannot fail.
    brs_check(
        DbBackup::keepsRowsFor('tblSettings') === true
        && DbBackup::keepsRowsFor('tblTotpBackupCodes') === true
        && DbBackup::keepsRowsFor('tblEvents') === false
        && DbBackup::keepsRowsFor('tblSettings; DROP TABLE tblUsers') === false,
        'and DbBackup::keepsRowsFor() is the ONE test of that, so neither writer nor the page keeps a copy of the list'
    );
    brs_check(
        $backup->putHeldRowsBack('tblSettings; DROP TABLE tblUsers') === ['success' => false, 'put_back' => 0, 'still_missing' => 0,
            'error' => 'This portal does not keep rows for tblSettings; DROP TABLE tblUsers.'],
        'a name with a statement glued on the end is simply not on the list, so it never reaches SQL'
    );

    // Break the world once more so there is something to discard.
    $again = $backup->restoreAll($old, false);
    brs_check($again['success'] === true && $waiting() === $orgSettings + 3, 'a second restore keeps the same rows again', 'waiting: ' . $waiting());
    $gone = $backup->discardHeldRows('tblSettings');
    brs_check($gone === $orgSettings, 'discarding takes only the rows for the table asked about (' . $orgSettings . ')', 'discarded: ' . $gone);
    brs_check($waiting() === 3, 'and leaves the three sign-in codes waiting', 'waiting: ' . $waiting());
    brs_check(
        $settingRows() === 0,
        'discarding does NOT put the row back — it is the deliberate "I accept this loss" button, and the page says so',
        'setting: ' . $settingRows()
    );

    // ---------------------------------------------------------------------
    // F. A SNAPSHOT THAT SIMPLY DOES NOT CONTAIN THE TABLE.
    //
    //    This is the case the first version of the fix MISSED, and no other
    //    check here could have caught it. The rescue asked "is this table on
    //    the held-back list", and that list is built only from names the
    //    manifest itself holds — so a snapshot whose manifest named `tblSites`
    //    but NOT `tblSettings` restored the sites, let the cascade wipe every
    //    per-organisation settings row, rescued nothing, and printed no #694
    //    warning at all. An imported snapshot, or a hand-edited one, is exactly
    //    that shape. The question has to be "is this table being PUT BACK".
    //
    //    Note this snapshot still SAYS it covers the whole database, which is
    //    what makes the check decisive: it cannot be passing by the held-back
    //    route, because nothing is held back.
    // ---------------------------------------------------------------------
    // Housekeeping, NOT a check: `put_back >= 0` was written here and in
    // section G, and `put_back` is always >= 0, so both "passed" whatever
    // happened. A line that cannot fail should not be counted as a check.
    $backup->putHeldRowsBack('tblSettings');
    brs_putHeldBackRows($heldBackWas);
    brs_sql('DELETE FROM tblRestoreHeldRows');
    brs_check(
        $waiting() === 0 && $settingRows() === 1,
        'the world is back to one settings row and nothing waiting, so the next part starts from a known state',
        'waiting: ' . $waiting() . ', setting: ' . $settingRows()
    );

    $partial = Brs::$root . '/p27/no-settings-table-at-all';
    $whole   = $backup->snapshot('proof 27, whole');
    if (brs_check($whole['success'] === true, 'a snapshot that DOES say it covers the whole database is taken', brs_say($whole)) === true) {
        brs_copyFolder((string) $whole['directory'], $partial);
        $cut = json_decode((string) file_get_contents($partial . '/_manifest.json'), true);
        unset($cut['tables']['tblSettings']);
        @unlink($partial . '/tblSettings.jsonl');
        @unlink($partial . '/tblSettings.json');
        file_put_contents($partial . '/_manifest.json', json_encode($cut));
        brs_check(
            ($cut['whole_database'] ?? null) === true
            && isset($cut['tables']['tblSettings']) === false
            && isset($cut['tables']['tblSites']) === true,
            'and edited so it holds tblSites but NOT tblSettings, while still saying it covers the whole database — so nothing is held back and the old reading would rescue nothing'
        );
        $cutResult = $backup->restoreAll($partial, false);
        brs_check($cutResult['success'] === true, 'that snapshot restores', brs_say($cutResult));
        $cutSaid = implode(' ', (array) ($cutResult['warnings'] ?? []));
        brs_check(
            $waiting() === $orgSettings,
            'AND EVERY ROW THE CASCADE TOOK IS STILL KEPT, although the table was never held back — it simply was not in the snapshot (' . $orgSettings . ' expected, ' . $waiting() . ' kept)',
            'the rescue is either still asking "is it held back" rather than "is it being put back", or it rescued only some'
        );
        brs_check(
            stripos($cutSaid, 'being kept for you on the Backup page') !== false,
            'and the warning says so, rather than leaving only the older generic count',
            $cutSaid
        );
        $backup->putHeldRowsBack('tblSettings');
        brs_sql('DELETE FROM tblRestoreHeldRows');
        brs_putHeldBackRows($heldBackWas);
    }

    // ---------------------------------------------------------------------
    // G. A DATABASE WHOSE UPGRADE HAS NOT BEEN RUN: the rows are NAMED and
    //    lost, and the restore still goes ahead.
    //
    //    Four of the eight sentences cascadeWarning() can produce are the
    //    `canKeep === false` ones, and until this section NOTHING exercised any
    //    of them — the independent check found that, and proof 27's own "what
    //    this cannot show" list had not mentioned it. The holding table is
    //    renamed out of the way to reach them, which is what a database that
    //    has had the files deployed but not the upgrade really looks like to
    //    `holdingTableExists()`.
    // ---------------------------------------------------------------------
    // 🧱 RENAMED TO A NAME THAT IS NOT `tbl%`, AND THE SNAPSHOT TAKEN AFTERWARDS.
    //    Both details matter, and the first version of this section got both
    //    wrong — it renamed the table to `tblRestoreHeldRowsHidden` and restored
    //    the snapshot taken EARLIER in this proof, which CONTAINS
    //    `tblRestoreHeldRows`. The restore then failed outright with "Table
    //    ... doesn't exist", because a snapshot that names a table the database
    //    no longer has cannot be put back — which is correct behaviour and
    //    nothing to do with #694.
    //
    //    The real situation is a database with the new FILES and not the
    //    migration: it has no holding table, and its snapshots have none
    //    either, because they were taken before the table existed. So the
    //    snapshot has to be taken while the table is away, and the hiding name
    //    must not match `tbl%` or both the legacy writer and DbBackup would
    //    pick it up under its temporary name.
    brs_sql('RENAME TABLE tblRestoreHeldRows TO zzHeldRowsHidden');
    try {
        $beforeUpgrade = Brs::$root . '/p27/taken-before-the-upgrade';
        brs_legacySnapshot(brs_connect(), $beforeUpgrade);
        brs_check(
            is_file($beforeUpgrade . '/tblRestoreHeldRows.json') === false
            && is_file($beforeUpgrade . '/tblRestoreHeldRows.jsonl') === false,
            'a snapshot taken on a database with no holding table does not contain one, as a real pre-upgrade snapshot does not'
        );
        // ⏱️ THE REHEARSAL GOES FIRST, and the order is the point. Run after the
        //    real restore it produced NO cascade warning at all and this check
        //    failed — rightly: the real restore had already let the cascade take
        //    those rows, and with no holding table they were not kept, so by then
        //    there was nothing left to lose and nothing to warn about. A
        //    rehearsal changes nothing, so running it first leaves the world
        //    exactly as the real restore needs it.
        $noTableDry     = $backup->restoreAll($beforeUpgrade, true);
        $noTableDrySaid = implode(' ', (array) ($noTableDry['warnings'] ?? []));
        brs_check(
            stripos($noTableDrySaid, 'could NOT be kept') !== false
            && stripos($noTableDrySaid, 'Run the database upgrade and they would be kept next time') !== false
            && stripos($noTableDrySaid, 'have NOT been kept') === false,
            'a REHEARSAL on a database with no holding table says what WOULD happen and what to do about it, with no clause in the past tense',
            $noTableDrySaid
        );

        $noTable = $backup->restoreAll($beforeUpgrade, false);
        brs_check(
            $noTable['success'] === true,
            'with no holding table the restore STILL GOES AHEAD — refusing it would block a recovery at the one moment somebody is recovering',
            brs_say($noTable)
        );
        $noTableSaid = implode(' ', (array) ($noTable['warnings'] ?? []));
        brs_check(
            stripos($noTableSaid, 'have NOT been kept') !== false
            && stripos($noTableSaid, 'the holding table is not there') !== false,
            'and it says plainly that the rows were NOT kept, and why',
            $noTableSaid
        );
        brs_check(
            stripos($noTableSaid, 'most likely this database has not had its upgrade run') !== false,
            'and says that as the LIKELIEST reason rather than asserting it: a hand-dropped table looks the same to the portal',
            $noTableSaid
        );
        // 🎯 THE CLAUSE THAT WAS WRONG BOTH WAYS ROUND. It must not promise the
        //    snapshot holds a copy (false when the snapshot does not cover the
        //    table) and must not promise currency alone either. Reached only
        //    where NOTHING was kept, so it is the administrator's one
        //    instruction.
        brs_check(
            stripos($noTableSaid, 'depends on the snapshot') !== false
            && stripos($noTableSaid, 'only if it covers') !== false
            && stripos($noTableSaid, 'only for rows that existed when it was taken') !== false,
            'and what the snapshot holds is stated as TWO conditions — does it cover the table, and did the row exist then — never as a promise that a copy is in there',
            $noTableSaid
        );
        brs_check(
            stripos($noTableSaid, 'are in it as they stood then') === false
            && stripos($noTableSaid, 'What they were is in the snapshot') === false,
            'and NEITHER of the two earlier wordings survives, each of which promised a copy that may not exist',
            $noTableSaid
        );
    } finally {
        // Whatever happened, the table goes back: every later proof compares the
        // whole database, and brs_reset() would otherwise report it missing for
        // the rest of the run.
        brs_sql('RENAME TABLE zzHeldRowsHidden TO tblRestoreHeldRows');
    }
    brs_check(
        (int) Brs::$writer->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'tblRestoreHeldRows'")->fetch_row()[0] === 1,
        'and the holding table is back where it belongs'
    );
    brs_putHeldBackRows($heldBackWas);
    brs_sql('DELETE FROM tblRestoreHeldRows');

    // ---------------------------------------------------------------------
    // H. Mend the world. This proof broke it several times.
    // ---------------------------------------------------------------------
    $backup->putHeldRowsBack('tblTotpBackupCodes');
    brs_sql('DELETE FROM tblRestoreHeldRows');
    brs_putHeldBackRows($heldBackWas);
    brs_checkSame($before, 'the whole database is back to how this proof found it, and the holding table is empty');
}

/**
 * 28 - rows waiting to be put back survive a restore (#697).
 *
 * WHAT GOES WRONG WITHOUT IT. `tblRestoreHeldRows` is an ordinary table from
 * migration 233 on, so a whole-database restore empties it and fills it again
 * from the snapshot. A snapshot taken BEFORE some rows were kept holds none of
 * them, so restoring it threw those rows away - and a waiting row is the only
 * copy of itself anywhere outside the snapshot being restored FROM. That is the
 * silent loss #694 exists to stop, one door along, and until 31 October 2026
 * the restore only WARNED about it, which asks somebody mid-recovery to read a
 * warning.
 *
 * The one-table half of #697 is proved in proof 26, which asks every name on
 * `WHOLE_DATABASE_ONLY` to be refused on its own and now asks it of this table
 * too. This proof is about the WHOLE restore, which is the case that matters:
 * refusing it would block a recovery at the one moment somebody is recovering.
 *
 * WHICH SNAPSHOT IS DANGEROUS, because the first version of this proof had it
 * backwards. The carry is needed by a snapshot that CONTAINS the holding table,
 * which in practice means a modern one. A snapshot in the old form predates the
 * table and cannot hold it (section A), and a modern snapshot that happens not
 * to hold it is safe for the same reason. Putting the table on
 * `WHOLE_DATABASE_ONLY` changes a WHOLE restore only for a manifest somebody has
 * edited the flag out of, which is section G.
 *
 * WHAT THIS PROOF CANNOT SHOW, said plainly:
 *
 *   - The ceiling. Reaching it needs more than `CASCADE_RESCUE_MAX_ROWS`
 *     (20,000) rows waiting at once, which this harness does not build. The
 *     independent check reached it by hand and found the old behaviour — carry
 *     nothing, let the snapshot's copy replace them — lost every waiting row;
 *     restoreAllWork() now leaves that table alone instead, and nothing
 *     automatic exercises it.
 *   - `couldNotReadKeptRowsWarning()`. It needs a read of the holding table to
 *     return false rather than throw, which `MYSQLI_REPORT_STRICT |
 *     MYSQLI_REPORT_ERROR` prevents; it exists so that path cannot fail
 *     silently if that ever changes.
 *   - A server with `lower_case_table_names = 1`, where every one of these
 *     comparisons used to answer false and BOTH safety nets were inert. This
 *     harness runs one server, set to 0. namedIn() and forTable() are where it
 *     is handled; only a second server proves it, and an independent check
 *     running one found that fixing namedIn() alone left the restore REFUSING
 *     outright while a row was waiting. The guard against a regression is
 *     tools/audit-checks/check_table_name_comparisons.py, not anything here.
 *   - Two administrators restoring at the same moment. A restore closes the
 *     portal, so this is not a race the portal allows, but nothing here proves
 *     that either.
 *   - WHETHER the decision not to carry a row the snapshot records as already
 *     put back is the RIGHT one. Section E2 now pins the decision in both
 *     directions — reverse it and E2 fails — but whether it should be reversed
 *     is a judgement, written down beside readWaitingHeldRows(). What goes with
 *     such a row is the record that somebody returned it.
 *   - That a carried row came back under a DIFFERENT number is not reported to
 *     anybody. Section E proves no row is lost; nothing claims the number is
 *     kept, and the page lists rows rather than numbers.
 *   - The help page's own words. Nothing in this repository reads
 *     `_apps/help/disaster-recovery.php`, and its sentence about this feature
 *     has already been turned false once and corrected.
 */
function brs_proof28(): void
{
    $backup = brs_backup('p28');

    // 🧱 One made-up organisation with a setting of its own, and one made-up
    //    account with two sign-in codes - one spent, one not, because the
    //    record of which have been spent is exactly what WHOLE_DATABASE_ONLY
    //    exists to protect. No real person; the "codes" are not codes and are
    //    never hashed, printed or compared.
    brs_sql(
        "INSERT INTO tblSites (siteID, siteName, siteKey, timezone) VALUES (970960, 'Proof 28 organisation', 'brs-p28', 'Europe/London')",
        "INSERT INTO tblSettings (settingID, siteID, settingKey, settingValue, defaultValue, isSensitive, updatedAt) "
        . "VALUES (970961, 970960, 'org.address.line1', 'Proof 28 address', '', 0, '2026-01-02 00:00:00')",
        "INSERT INTO tblUsers (userID, emailAddress) VALUES (970960, 'brs-p28@example.invalid')",
        "INSERT INTO tblTotpBackupCodes (codeID, userID, codeHash, isUsed, usedAt) VALUES "
        . "(970960, 970960, 'not-a-real-hash-p28-1', 0, NULL), "
        . "(970961, 970960, 'not-a-real-hash-p28-2', 1, '2026-10-20 08:00:00')"
    );
    $before      = brs_fingerprint();
    $heldBackWas = brs_savedHeldBack();

    // Counters asked of the database every time, never remembered.
    $waiting = static fn (): int => (int) Brs::$writer->query('SELECT COUNT(*) FROM tblRestoreHeldRows WHERE putBackAtUtc IS NULL')->fetch_row()[0];
    $marked  = static fn (): int => (int) Brs::$writer->query('SELECT COUNT(*) FROM tblRestoreHeldRows WHERE putBackAtUtc IS NOT NULL')->fetch_row()[0];
    $codes   = static fn (): int => (int) Brs::$writer->query('SELECT COUNT(*) FROM tblTotpBackupCodes WHERE codeID >= 970960')->fetch_row()[0];

    // 📋 EVERY VALUE OF EVERY WAITING ROW, not just how many there are. "They
    //    are still there" has to mean the VALUES are still there: a carry that
    //    kept the right number of rows and lost the copy inside them would pass
    //    a count. `heldID` is deliberately left out - a carried row may
    //    legitimately come back under a new number (section E), and pinning the
    //    number would make that correct behaviour look like a fault.
    $rowText = static function (): string {
        $out = [];
        $rows = Brs::$writer->query(
            'SELECT tableName, siteID, userID, rowJson, snapshotName, heldAtUtc FROM tblRestoreHeldRows '
            . 'WHERE putBackAtUtc IS NULL'
        );
        while (($row = $rows->fetch_assoc()) !== null) {
            $out[] = implode('|', array_map(static fn ($value): string => (string) $value, $row));
        }
        $rows->free();
        // Sorted in PHP rather than by the database: this is a comparison of a
        // SET of rows, and ORDER BY on a JSON column is not something to rely
        // on across engines.
        sort($out);

        return implode("\n", $out);
    };

    brs_check($waiting() === 0 && $marked() === 0, 'the world starts with nothing being kept at all', 'waiting: ' . $waiting() . ', marked: ' . $marked());

    // 📸 A WHOLE snapshot taken BEFORE anything is kept. This is the dangerous
    //    one: it SAYS it covers the whole database, so nothing is held back and
    //    its own empty copy of the holding table is written over whatever is
    //    there by the time it is restored.
    $takenEmpty = $backup->snapshot('proof 28, before anything was kept');
    if (brs_check($takenEmpty['success'] === true, 'a whole snapshot is taken while the holding table is empty', brs_say($takenEmpty)) === false) {
        return;
    }
    $emptyCopy = (string) $takenEmpty['directory'];
    $manifest  = json_decode((string) file_get_contents($emptyCopy . '/_manifest.json'), true);
    brs_check(
        ($manifest['whole_database'] ?? null) === true && isset($manifest['tables']['tblRestoreHeldRows']) === true,
        'and that snapshot both says it covers the whole database AND contains the holding table - so nothing about it is held back'
    );

    // ---------------------------------------------------------------------
    // A. Rows come to be waiting the way they really do: an old-form restore
    //    lets the cascade take them, and they are kept instead of lost (#694).
    // ---------------------------------------------------------------------
    $old = Brs::$root . '/p28/upgrade-20260902-120000';
    brs_legacySnapshot(brs_connect(), $old);
    $madeThem = $backup->restoreAll($old, false);
    brs_check($madeThem['success'] === true, 'an old-form snapshot is put back', brs_say($madeThem));
    $madeSaid = implode(' ', (array) ($madeThem['warnings'] ?? []));
    // 🛡️ WHY THE OLD FORM IS ALREADY SAFE, AND WHY MY FIRST REASON FOR IT WAS
    //    WRONG. `tblRestoreHeldRows` joined WHOLE_DATABASE_ONLY for #697, and I
    //    wrote a check here saying an old-form snapshot therefore "leaves it
    //    alone entirely" - and four documents describing that as the change's
    //    second effect. It passed, because brs_legacySnapshot() read every live
    //    `tbl%` table and so put the holding table INTO a snapshot no customer
    //    can have one of. A snapshot in this form has no `whole_database` flag,
    //    so it predates that flag (27 October 2026); the holding table arrived
    //    with migration 233 (31 October 2026). It CANNOT be in there.
    //
    //    The old form is safe for the simpler reason: the table is not in the
    //    snapshot, so it is never emptied and never refilled. That is the same
    //    reason a modern snapshot that happens not to contain it is safe, and it
    //    has nothing to do with WHOLE_DATABASE_ONLY. The addition matters for a
    //    ONE-table restore (proof 26) and for a hand-edited manifest (section G
    //    below), and for nothing else. Found by the independent check.
    //
    //    So this now checks the fixture is REALISTIC, which is what the first
    //    version failed to do, and the three names the restore really holds back.
    brs_check(
        is_file($old . '/tblRestoreHeldRows.json') === false
        && isset(json_decode((string) file_get_contents($old . '/_manifest.json'), true)['tables']['tblRestoreHeldRows']) === false,
        'the old-form snapshot does NOT contain the holding table, as no real snapshot in that form can',
        'brs_legacySnapshot() is putting a table into a snapshot that predates it'
    );
    brs_check(
        stripos($madeSaid, 'tblRestoreHeldRows') === false
        && stripos($madeSaid, 'tblSettings') !== false
        && stripos($madeSaid, 'left exactly as they are') !== false,
        'and the restore holds back the tables it DOES contain, which does not include the holding table - so nothing can write over the kept rows',
        $madeSaid
    );
    // 🧪 THE GLOSS ON "each of those", positive clause first. The #697 package
    //    added a fourth example to it ("which rows an earlier restore kept for
    //    you") on the assumption the holding table would be among the names in
    //    this sentence. It is not, as the check above has just established, so
    //    the clause attributed to tblMigrations, tblSettings and
    //    tblTotpBackupCodes a thing none of them records. Nothing pinned the
    //    clause either way; this is that pin. The positive half comes first,
    //    because a check made only of an absence passes when the whole sentence
    //    stops being printed.
    brs_check(
        stripos($madeSaid, 'which migrations have run') !== false
        && stripos($madeSaid, 'which backup codes have been used') !== false
        && stripos($madeSaid, 'what the settings now say') !== false
        && stripos($madeSaid, 'rows an earlier restore kept for you') === false,
        'and the sentence saying what those tables record gives examples that are TRUE of them, and does not claim they record the rows an earlier restore kept',
        $madeSaid
    );
    $held = $waiting();
    brs_check($held >= 3, 'that restore leaves rows waiting to be put back - at least the two sign-in codes and one settings row (' . $held . ')', 'waiting: ' . $held);
    brs_check($codes() === 0, 'and the cascade really did take the sign-in codes, so those waiting rows are the only copy of them', 'codes: ' . $codes());

    // ---------------------------------------------------------------------
    // B. The rehearsal: it says what WOULD happen, in the future tense, and
    //    changes nothing.
    // ---------------------------------------------------------------------
    $stateBefore = brs_fingerprint();
    $rehearsal   = $backup->restoreAll($emptyCopy, true);
    brs_check($rehearsal['success'] === true, 'a rehearsal of the modern snapshot runs', brs_say($rehearsal));
    $rehearsalSaid = implode(' ', (array) ($rehearsal['warnings'] ?? []));
    brs_check(
        stripos($rehearsalSaid, 'would have to be written again after this restore') !== false
        && stripos($rehearsalSaid, 'had to be written again') === false
        && stripos($rehearsalSaid, 'was written again') === false,
        'and says in the future tense what a real restore WOULD write again - no clause of it is in the past tense',
        $rehearsalSaid
    );
    brs_check(
        stripos($rehearsalSaid, 'They would still be waiting on the Backup page afterwards') !== false,
        'and says where they would still be afterwards, which is the thing an administrator needs to know',
        $rehearsalSaid
    );
    // ⚖️ "NO VALUE CHANGED", NOT "NOTHING CHANGED AT ALL", and the difference
    //    was measured by the independent check. A rehearsal runs inside the
    //    transaction and rolls back, so no ROW survives it - but an INSERT that
    //    is rolled back still consumes an AUTO_INCREMENT number, so a rehearsal
    //    that reaches the clashing-number branch leaves the next `heldID` one
    //    higher. brs_checkSame() compares values and cannot see that, which is
    //    exactly why the claim had to be narrowed rather than left to it.
    brs_checkSame($stateBefore, 'and the rehearsal left every value of every table as it was, the holding table included');

    // ---------------------------------------------------------------------
    // C. The real restore of a snapshot taken BEFORE the rows were kept. This
    //    is the whole point of #697.
    // ---------------------------------------------------------------------
    // One row is put back first, so this also covers what happens to a row that
    // is no longer waiting. The settings rows can go back because the cascade
    // took them and this snapshot has not been restored yet.
    $putBack = $backup->putHeldRowsBack('tblSettings');
    brs_check(
        ($putBack['success'] ?? false) === true && (int) ($putBack['put_back'] ?? 0) > 0 && $marked() > 0,
        'first, the settings rows are put back, so there is a FINISHED record in the table as well as waiting ones',
        brs_say($putBack)
    );
    $wasWaiting = $waiting();
    $wasText    = $rowText();
    brs_check($wasWaiting > 0, 'and sign-in code rows are still waiting (' . $wasWaiting . ')', 'waiting: ' . $wasWaiting);

    $carried = $backup->restoreAll($emptyCopy, false);
    brs_check($carried['success'] === true, 'the modern snapshot - whose own copy of the holding table is EMPTY - is put back', brs_say($carried));
    brs_check(
        $waiting() === $wasWaiting,
        'AND EVERY WAITING ROW IS STILL WAITING (' . $wasWaiting . ' expected, ' . $waiting() . ' there): the restore carried them through instead of writing over them',
        'this is the #697 fault: the snapshot\'s own empty copy of the holding table replaced them'
    );
    brs_check(
        $rowText() === $wasText,
        'and every VALUE of every one of them is unchanged - the table it came from, whose it was, the copy of the row itself, and when it was kept',
        'before:' . "\n" . $wasText . "\n" . 'after:' . "\n" . $rowText()
    );
    $carriedSaid = implode(' ', (array) ($carried['warnings'] ?? []));
    brs_check(
        stripos($carriedSaid, 'had to be written again after this restore') !== false
        && stripos($carriedSaid, 'They are still waiting on the Backup page') !== false
        && stripos($carriedSaid, 'would') === false,
        'and the answer says so in the past tense, with no clause left in the future',
        $carriedSaid
    );
    // 🔢 NEITHER "All" NOR ANY CLAIM ABOUT WHAT THE SNAPSHOT HOLDS. The first
    //    version said "All %d rows ... were carried through" and "this snapshot
    //    ... does not include them", and BOTH are false in section D's branch,
    //    where the snapshot holds some of the waiting rows and the number is
    //    only the count of those written again. Found by the independent check,
    //    which ran it with four waiting and two in the snapshot and read "All 2
    //    rows kept for you" to an administrator who could see four.
    brs_check(
        stripos($carriedSaid, 'All ') === false
        && stripos($carriedSaid, 'does not include') === false
        && stripos($carriedSaid, 'Every row') === false,
        'and never says "All" of a number counting only the rows it wrote again, never claims what the snapshot does not hold, and never promises anything about EVERY waiting row (ONE branch breaks that: a row the snapshot records as already put back)',
        $carriedSaid
    );
    // 🧾 And the FINISHED record went, which is deliberate rather than an
    //    oversight: a put-back row is history, and the snapshot holds the
    //    history as it stood when it was taken. Checked so that a later change
    //    to carry those too cannot happen silently.
    brs_check(
        $marked() === 0,
        'while the FINISHED record of the row already put back is gone, replaced by the snapshot\'s own history - deliberate, and this check is what stops it changing by accident',
        'marked: ' . $marked()
    );

    // ---------------------------------------------------------------------
    // D. A snapshot taken WHILE the rows were waiting: nothing is duplicated.
    // ---------------------------------------------------------------------
    $takenFull = $backup->snapshot('proof 28, while rows were waiting');
    if (brs_check($takenFull['success'] === true, 'a snapshot is taken while rows are waiting', brs_say($takenFull)) === true) {
        $fullCopy = (string) $takenFull['directory'];
        $again    = $backup->restoreAll($fullCopy, false);
        brs_check($again['success'] === true, 'and put straight back again', brs_say($again));
        brs_check(
            $waiting() === $wasWaiting && $rowText() === $wasText,
            'nothing is doubled: the snapshot\'s own copy of each row IS that row, so the carry leaves it alone (' . $waiting() . ')',
            'the carry is inserting rows the snapshot already put back'
        );
        $againSaid = implode(' ', (array) ($again['warnings'] ?? []));
        brs_check(
            stripos($againSaid, 'carried through this restore') === false,
            'and nothing is said about carrying rows through, because nothing needed carrying',
            $againSaid
        );

        // -----------------------------------------------------------------
        // E. A DIFFERENT row already sitting at that number.
        //
        //    HOW THIS HAPPENS IN PRODUCTION, corrected after the independent
        //    check measured the route this comment first gave. It is NOT "a
        //    snapshot taken after rows were discarded and others kept":
        //    `emptyTable()` uses DELETE rather than TRUNCATE (that was the whole
        //    bug in #472) and `discardHeldRows()` deletes too, so the `heldID`
        //    counter never rewinds and a discarded number is never handed out
        //    again. Measured: two rows, a discard, a new keep - the new row is
        //    number 3, not 1.
        //
        //    Two routes that are real. An IMPORTED snapshot, from an
        //    installation whose numbering ran differently. And, on one
        //    installation: restore a snapshot holding FEWER kept rows, which
        //    leaves the counter at that snapshot's highest number plus one, let
        //    a later restore keep new rows at those reused numbers, then restore
        //    a snapshot taken between the two.
        //
        //    Built here by hand, because from the carry's point of view the
        //    situation is just "the number I want is taken by somebody else",
        //    and two more whole restores would prove nothing extra.
        // -----------------------------------------------------------------
        // 🎯 ONE SUB-CASE PER IDENTITY COLUMN, AND THAT IS THE WHOLE POINT OF
        //    DOING IT THREE TIMES.
        //
        //    `DbBackup::sameHeldRow()` compares FOUR columns - tableName,
        //    siteID, userID and heldAtUtc. The first version of this section
        //    made its hand-made row differ in `tableName`, which is the one
        //    column a narrowing would keep: the independent check narrowed the
        //    comparison to `foreach (['tableName'] as $column)` and all THIRTY
        //    checks of this proof stayed green, while a real waiting row was
        //    silently LOST - the restore reported success with no carry warning
        //    at all. Three quarters of the identity was guarded by nothing.
        //
        //    So there is a sub-case PER COLUMN below, each differing from the
        //    snapshot's row at that number in exactly ONE of the four. Narrow
        //    the comparison to any proper subset and at least one of them takes
        //    the "already" branch, drops its row, and fails.
        //
        //    THERE USED TO BE THREE SUB-CASES FOR FOUR COLUMNS, and the claim
        //    above was written anyway. All three shared the snapshot row's
        //    `tableName`, so dropping `tableName` from the comparison was
        //    invisible: the independent check planted
        //    `['siteID', 'userID', 'heldAtUtc']` - a proper subset - and all 47
        //    checks passed. An overstated guarantee is worse than none.
        //
        //    WHICH SOURCE ROW EACH SUB-CASE USES, because it decides whether the
        //    fixture is one production can produce. A kept `tblSettings` row
        //    always has a `siteID` and never a `userID`; a kept
        //    `tblTotpBackupCodes` row is the reverse (holdRescuedRows() copies
        //    whichever the row has). So the `siteID` case is built on a settings
        //    row and the `userID` case on a code row, which makes each one a row
        //    a real restore could have kept. The `tableName` case cannot be: it
        //    needs two rows alike in `siteID`, `userID` and `heldAtUtc` and
        //    differing only in the table, which those two shapes cannot both be.
        //    It is DECLARED synthetic, and what it proves is narrow and still
        //    worth proving - that `tableName` is part of the comparison at all.
        // 🧱 THIS SECTION BUILDS ITS OWN TWO ROWS AND ITS OWN SNAPSHOT, one of
        //    each shape, because by this point in the proof only the sign-in
        //    code rows are still waiting - section C put the settings rows back.
        //    Each row is in a shape a real restore produces: holdRescuedRows()
        //    copies whichever of `siteID` and `userID` the kept row has, so a
        //    settings row has a `siteID` and no `userID` and a code row the
        //    reverse.
        brs_sql('DELETE FROM tblRestoreHeldRows');
        brs_sql(
            'INSERT INTO tblRestoreHeldRows (tableName, siteID, userID, rowJson, snapshotName, heldAtUtc) VALUES '
            . "('tblSettings', 970960, NULL, "
            . "'{\"settingID\": 970961, \"siteID\": 970960, \"settingKey\": \"org.address.line1\"}', "
            . "'proof 28, section E world', '2026-10-29 07:00:00'), "
            . "('tblTotpBackupCodes', NULL, 970960, "
            . "'{\"codeID\": 970960, \"userID\": 970960, \"codeHash\": \"not-a-real-hash-p28-1\"}', "
            . "'proof 28, section E world', '2026-10-29 07:00:00')"
        );
        $wasWaiting = $waiting();
        $twoShapes  = $backup->snapshot('proof 28, one kept row of each shape');
        $fullCopy   = (string) ($twoShapes['directory'] ?? '');
        $sourceRows = [];
        if (brs_check($twoShapes['success'] === true && $wasWaiting === 2,
            'section E builds its own world: one kept row of each shape, and a snapshot holding both',
            brs_say($twoShapes) . ' waiting: ' . $wasWaiting) === true) {
            $rs = Brs::$writer->query(
                'SELECT heldID, tableName, siteID, userID, heldAtUtc FROM tblRestoreHeldRows ORDER BY heldID'
            );
            while (($row = $rs->fetch_assoc()) !== null) {
                $sourceRows[(string) $row['tableName']] = $row;
            }
            $rs->free();
        }
        if (brs_check(
            isset($sourceRows['tblSettings']) === true && isset($sourceRows['tblTotpBackupCodes']) === true,
            'and the snapshot holds a kept row of BOTH shapes, so each sub-case below can be built on one a real restore could have kept',
            brs_say(array_keys($sourceRows))
        ) === true) {
            $settingsRow = $sourceRows['tblSettings'];
            $codeRow     = $sourceRows['tblTotpBackupCodes'];
            $asText      = static fn (?string $value): string => $value === null ? 'NULL' : (string) (int) $value;
            $cases = [
                // Another organisation's settings row, kept in the same restore.
                'siteID' => [
                    'id'    => (int) $settingsRow['heldID'],
                    'table' => 'tblSettings',
                    'site'  => (string) (((int) $settingsRow['siteID']) + 500),
                    'user'  => $asText($settingsRow['userID']),
                    'when'  => (string) $settingsRow['heldAtUtc'],
                    'real'  => true,
                ],
                // Another person's sign-in code, kept in the same restore.
                'userID' => [
                    'id'    => (int) $codeRow['heldID'],
                    'table' => 'tblTotpBackupCodes',
                    'site'  => $asText($codeRow['siteID']),
                    'user'  => (string) (((int) $codeRow['userID']) + 500),
                    'when'  => (string) $codeRow['heldAtUtc'],
                    'real'  => true,
                ],
                // The same row kept by an EARLIER restore, which is how two kept
                // rows come to differ only in when they were kept.
                'heldAtUtc' => [
                    'id'    => (int) $settingsRow['heldID'],
                    'table' => 'tblSettings',
                    'site'  => $asText($settingsRow['siteID']),
                    'user'  => $asText($settingsRow['userID']),
                    'when'  => '2001-02-03 04:05:06',
                    'real'  => true,
                ],
                // SYNTHETIC, and declared: see the note above. It proves only
                // that `tableName` is compared at all.
                'tableName' => [
                    'id'    => (int) $settingsRow['heldID'],
                    'table' => 'tblTotpBackupCodes',
                    'site'  => $asText($settingsRow['siteID']),
                    'user'  => $asText($settingsRow['userID']),
                    'when'  => (string) $settingsRow['heldAtUtc'],
                    'real'  => false,
                ],
            ];
            foreach ($cases as $differsIn => $case) {
                brs_sql('DELETE FROM tblRestoreHeldRows');
                $marker = 'proof 28, differs only in ' . $differsIn;
                brs_sql(
                    'INSERT INTO tblRestoreHeldRows (heldID, tableName, siteID, userID, rowJson, snapshotName, heldAtUtc) VALUES ('
                    . $case['id'] . ", '" . $case['table'] . "', " . $case['site'] . ', ' . $case['user'] . ", "
                    . "'{\"settingID\": 970962, \"siteID\": 970960, \"settingKey\": \"org.address.line2\", \"settingValue\": \"numbered to collide\"}', "
                    . "'" . $marker . "', '" . $case['when'] . "')"
                );
                $mine  = $rowText();
                $moved = $backup->restoreAll($fullCopy, false);
                brs_check(
                    $moved['success'] === true,
                    'the snapshot is put back over a waiting row with the SAME number, differing only in ' . $differsIn
                    . ($case['real'] === true ? '' : ' (a synthetic row: see the note above)'),
                    brs_say($moved)
                );
                brs_check(
                    $waiting() === $wasWaiting + 1,
                    'nothing is lost: the snapshot\'s rows are all back AND that row is there too, under a number of its own ('
                    . ($wasWaiting + 1) . ' expected, ' . $waiting() . ') - so ' . $differsIn . ' really is part of the identity',
                    'sameHeldRow() called two different rows the same, and the waiting row was dropped'
                );
                brs_check(
                    str_contains($rowText(), $marker) === true,
                    'and it is that row, with its own copy of the data intact, not the snapshot\'s row wearing its number',
                    $mine
                );
            }

            // -------------------------------------------------------------
            // E2. THE ONE CASE WHERE A WAITING ROW DELIBERATELY STOPS WAITING,
            //     and until now nothing could tell it from its opposite.
            //
            //     `sameHeldRow()` ignores `putBackAtUtc` on purpose. So a row
            //     waiting HERE, whose counterpart at the same number comes back
            //     from the snapshot marked PUT BACK, takes the "already" branch:
            //     the snapshot's history wins and the row stops being offered.
            //     That is right - the snapshot records that the row went home,
            //     and its data is in that snapshot's own `tblSettings` - but the
            //     independent check found that putting `putBackAtUtc` INTO the
            //     identity, which reverses the decision and re-offers the row,
            //     left all 47 checks green. A deliberate decision no check can
            //     tell from its opposite is not covered.
            //
            //     The state is reached in production by restoring an older
            //     snapshot (which resurrects a put-back row as waiting) and then
            //     a newer one. It is built here with the same two UPDATEs the
            //     portal itself makes, because the state is what matters and two
            //     more whole restores would prove nothing extra.
            // -------------------------------------------------------------
            brs_sql('DELETE FROM tblRestoreHeldRows');
            $doneId = (int) $settingsRow['heldID'];
            brs_sql(
                'INSERT INTO tblRestoreHeldRows (heldID, tableName, siteID, userID, rowJson, snapshotName, heldAtUtc) VALUES ('
                . $doneId . ", 'tblSettings', " . $asText($settingsRow['siteID']) . ', '
                . $asText($settingsRow['userID']) . ", "
                . "'{\"settingID\": 970964, \"settingKey\": \"org.address.line4\"}', "
                . "'proof 28, the snapshot says this one went home', '" . (string) $settingsRow['heldAtUtc'] . "')"
            );
            // Exactly what putHeldRowsBack() writes when a row goes home.
            brs_sql('UPDATE tblRestoreHeldRows SET putBackAtUtc = UTC_TIMESTAMP(), rowJson = NULL WHERE heldID = ' . $doneId);
            $doneSnap = $backup->snapshot('proof 28, this row has gone home');
            if (brs_check($doneSnap['success'] === true, 'a snapshot is taken in which that row is recorded as PUT BACK', brs_say($doneSnap)) === true) {
                // And now it is waiting again, which is the state restoring an
                // older snapshot leaves behind.
                brs_sql(
                    'UPDATE tblRestoreHeldRows SET putBackAtUtc = NULL, '
                    . "rowJson = '{\"settingID\": 970964, \"settingKey\": \"org.address.line4\"}' WHERE heldID = " . $doneId
                );
                brs_check($waiting() === 1, 'and the row is waiting again, as restoring an older snapshot would leave it', 'waiting: ' . $waiting());
                // 🎭 THE REHEARSAL FIRST, because HALF of stoppedWaitingWarning()
                //    was reached by nothing. The method holds four sentences keyed by
                //    (ahead/done, one/many), and this proof's only other rehearsal runs
                //    against a snapshot that CARRIES rows rather than stopping them
                //    waiting - so the two `ahead.*` sentences, the ones somebody reads
                //    BEFORE deciding whether to restore, were exercised by nothing. The
                //    independent check put the old untruth back into those two alone and
                //    all 483 checks passed. This is the #694 round-6 lesson over again.
                $ahead     = $backup->restoreAll((string) $doneSnap['directory'], true);
                $aheadSaid = implode(' ', (array) ($ahead['warnings'] ?? []));
                brs_check($ahead['success'] === true, 'a rehearsal of that snapshot runs', brs_say($ahead));
                brs_check(
                    stripos($aheadSaid, 'would no longer be offered on the Backup page') !== false
                    && stripos($aheadSaid, 'this restore would honour what the snapshot says') !== false
                    && stripos($aheadSaid, 'nothing would be lost') === false
                    && stripos($aheadSaid, 'is no longer offered') === false,
                    'and says in the future tense that the row WOULD stop being offered, with no clause in the past tense and no claim that nothing would be lost',
                    $aheadSaid === '' ? '(no warnings at all)' : $aheadSaid
                );
                brs_check($waiting() === 1, 'and the rehearsal left the row waiting, as a rehearsal must', 'waiting: ' . $waiting());
                $honoured     = $backup->restoreAll((string) $doneSnap['directory'], false);
                $honouredSaid = implode(' ', (array) ($honoured['warnings'] ?? []));
                brs_check($honoured['success'] === true, 'that snapshot is put back', brs_say($honoured));
                brs_check(
                    $waiting() === 0,
                    'and the row STOPS waiting, because the snapshot records it as already put back and the restore honours that - reverse this decision and nothing else here would notice',
                    'waiting: ' . $waiting() . ' (if this says 1, putBackAtUtc has been added to sameHeldRow() and the row is being offered again)'
                );
                brs_check(
                    stripos($honouredSaid, 'written again after this restore') === false,
                    'and nothing claims a row was written again, because none was',
                    $honouredSaid
                );
                // 📣 AND IT IS SAID OUT LOUD. This used to happen in complete
                //    SILENCE - measured by the independent check: waiting 1 before,
                //    0 after, zero warnings - while the Backup page claimed "the
                //    result always tells you what happened" and the help page listed
                //    this very case among the things the portal "will not do
                //    silently". Both sentences were true of nothing. The choice was
                //    to weaken them or to make them true; this is the second.
                // ⚠️ AND IT MUST NOT CLAIM NOTHING WAS LOST. This check used to
                //    REQUIRE the words "Nothing has been lost", which pinned an
                //    untrue clause in place: the code never looks at whether the
                //    snapshot holds the row's own table, and the independent check
                //    measured two ways it is false - a snapshot holding the
                //    holding table but not `tblSettings`, and an ordinary sequence
                //    where the waiting row held the LAST copy of a setting value
                //    and afterwards it was in no table and no kept row. A check
                //    that pins a reassurance is worse than no check: it makes the
                //    untruth load-bearing. This proof's own fixture is one of
                //    those worlds, which is why it never noticed.
                brs_check(
                    stripos($honouredSaid, 'recorded in this snapshot as having already been put back') !== false
                    && stripos($honouredSaid, 'no longer offered on the Backup page') !== false
                    && stripos($honouredSaid, 'honoured what the snapshot says') !== false
                    // Only the `done.*` wording, because $honouredSaid comes from a
                    // REAL restore. The rehearsal's wording is forbidden above, where
                    // it can actually appear - this clause used to forbid it here too,
                    // where it never can, which made the check look stronger than it
                    // was (the clause-that-cannot-fail shape, in the package that
                    // wrote the lesson).
                    && stripos($honouredSaid, 'Nothing has been lost') === false,
                    'and the answer SAYS the row is no longer offered and why, rather than letting it disappear in silence - and does NOT claim nothing was lost, which it cannot know',
                    $honouredSaid === '' ? '(no warnings at all)' : $honouredSaid
                );
            }
        }
    }

    // ---------------------------------------------------------------------
    // F. ONE waiting row, so the singular sentence is read as well as the
    //    plural one. Both are complete sentences in carriedWarning(), and the
    //    lesson of #694 is that nothing but reading them catches a wording
    //    fault.
    // ---------------------------------------------------------------------
    // Its own single row, rather than whatever the section before happened to
    // leave: section E2 deliberately ends with NO row waiting, and depending on
    // a previous section's leftovers is how this check came to ask for "exactly
    // one" of nothing.
    brs_sql('DELETE FROM tblRestoreHeldRows');
    brs_sql(
        'INSERT INTO tblRestoreHeldRows (tableName, siteID, userID, rowJson, snapshotName, heldAtUtc) VALUES '
        . "('tblSettings', 970960, NULL, "
        . "'{\"settingID\": 970961, \"siteID\": 970960, \"settingKey\": \"org.address.line1\"}', "
        . "'proof 28, section F world', '2026-10-29 08:00:00')"
    );
    brs_check($waiting() === 1, 'exactly one row is waiting', 'waiting: ' . $waiting());
    $one     = $backup->restoreAll($emptyCopy, false);
    $oneSaid = implode(' ', (array) ($one['warnings'] ?? []));
    brs_check($one['success'] === true, 'the snapshot with the empty holding table is put back again', brs_say($one));
    brs_check(
        $waiting() === 1,
        'the single waiting row is carried through as well',
        'waiting: ' . $waiting()
    );
    brs_check(
        stripos($oneSaid, 'One row kept for you by an earlier restore had to be written again') !== false
        && stripos($oneSaid, ' rows ') === false
        && stripos($oneSaid, 'All 1 ') === false,
        'and the sentence is written for ONE row throughout - never "All 1 rows", and no plural left anywhere in it',
        $oneSaid
    );

    // ---------------------------------------------------------------------
    // G. A HAND-EDITED MANIFEST: the one whole-restore case the
    //    WHOLE_DATABASE_ONLY addition really changes.
    //
    //    This is the honest version of the claim section A used to make. A
    //    snapshot only reaches the held-back path by NOT saying it covers the
    //    whole database, and a genuine snapshot of that kind predates the
    //    holding table and cannot contain it (section A). So the only snapshot
    //    that both CONTAINS the table and gets it held back is a modern one
    //    somebody has taken the flag out of - which is exactly what
    //    `whole_database` was added for in the first place (a manifest is an
    //    ordinary file in the folder). Without this section the addition's
    //    effect on a whole restore is exercised by nothing at all.
    // ---------------------------------------------------------------------
    $edited = Brs::$root . '/p28/flag-taken-out-by-hand';
    $modern = $backup->snapshot('proof 28, modern, to be edited');
    if (brs_check($modern['success'] === true, 'a modern snapshot is taken while a row is waiting', brs_say($modern)) === true) {
        brs_copyFolder((string) $modern['directory'], $edited);
        $cut = json_decode((string) file_get_contents($edited . '/_manifest.json'), true);
        unset($cut['whole_database']);
        file_put_contents($edited . '/_manifest.json', json_encode($cut));
        brs_check(
            isset($cut['whole_database']) === false && isset($cut['tables']['tblRestoreHeldRows']) === true,
            'and edited so it no longer says it covers the whole database while STILL containing the holding table - which only a hand-edited manifest can be'
        );
        // One more waiting row, so the live table and the snapshot's copy of it
        // differ. Without this the check below would pass whether the table was
        // held back or restored, because the two would be identical.
        brs_sql(
            "INSERT INTO tblRestoreHeldRows (tableName, siteID, userID, rowJson, snapshotName, heldAtUtc) VALUES "
            . "('tblSettings', 970960, NULL, '{\"settingID\": 970963, \"settingKey\": \"org.address.line3\"}', "
            . "'proof 28, kept after the snapshot was taken', '2026-10-31 09:00:00')"
        );
        $liveNow = $waiting();
        // 📌 THE TWO ROWS BY NAME, not the count, and the first version of this
        //    section got that wrong. A hand-edited manifest does not say it
        //    covers the whole database, so it holds back ALL FOUR names - which
        //    means `tblSettings` and `tblTotpBackupCodes` are held back too,
        //    their parents ARE replaced, and the #694 cascade rescue correctly
        //    KEEPS more rows. So the waiting count goes UP, which is right, and
        //    a check that the count was unchanged failed on correct behaviour.
        //    What matters here is that the two rows that were already waiting
        //    are still there, untouched, with their own copies of the data.
        // The two rows by their own snapshotName: the one section F left waiting
        //    and the one inserted just above. Named rather than counted, because
        //    the count legitimately GOES UP here (see the note below).
        $mineAlready = ['proof 28, section F world', 'proof 28, kept after the snapshot was taken'];
        $liveText    = $rowText();
        brs_check(
            $liveNow === 2
            && str_contains($liveText, $mineAlready[0]) === true
            && str_contains($liveText, $mineAlready[1]) === true,
            'and a second row is kept AFTER that snapshot was taken, so the live table and the snapshot differ',
            'waiting: ' . $liveNow . "\n" . $liveText
        );
        $heldBackRun = $backup->restoreAll($edited, false);
        brs_check($heldBackRun['success'] === true, 'the hand-edited snapshot is put back', brs_say($heldBackRun));
        $heldBackSaid = implode(' ', (array) ($heldBackRun['warnings'] ?? []));
        brs_check(
            stripos($heldBackSaid, 'tblRestoreHeldRows') !== false
            && stripos($heldBackSaid, 'does not say that it covers the whole database') !== false,
            'and the holding table is named among the tables left alone, which is what putting it on WHOLE_DATABASE_ONLY does to a whole restore',
            $heldBackSaid
        );
        $afterText = $rowText();
        brs_check(
            str_contains($afterText, $mineAlready[0]) === true
            && str_contains($afterText, $mineAlready[1]) === true
            && $waiting() >= $liveNow,
            'so both rows that were waiting are still there, untouched - the snapshot\'s own older copy of that table was not written over them',
            'before:' . "\n" . $liveText . "\n" . 'after:' . "\n" . $afterText
        );
        brs_check(
            $waiting() > $liveNow,
            'and MORE rows are waiting now, not fewer: the same hand-edited manifest holds the other three names back too, so the #694 cascade rescue kept their rows as well ('
            . $liveNow . ' before, ' . $waiting() . ' after)',
            'waiting: ' . $waiting()
        );
        brs_check(
            stripos($heldBackSaid, 'written again after this restore') === false,
            'and nothing was written again, because nothing was going to be written over',
            $heldBackSaid
        );
    }

    // ---------------------------------------------------------------------
    // H. Mend the world. This proof broke it several times.
    // ---------------------------------------------------------------------
    brs_sql('DELETE FROM tblRestoreHeldRows');
    brs_putHeldBackRows($heldBackWas);
    brs_checkSame($before, 'the whole database is back to how this proof found it, and the holding table is empty');
}

/**
 * 29 — a snapshot says whether it was read at ONE moment in time (#581).
 *
 * WHY THIS PROOF EXISTS, and why it can be run on one database server.
 *   `snapshot()` reads the tables one after another inside a transaction that
 *   asks the database for a single consistent view of all of them. TWO lines
 *   give that view, and the FIRST of them is the one that does the work on a
 *   host whose own isolation level is READ COMMITTED:
 *
 *       SET TRANSACTION ISOLATION LEVEL REPEATABLE READ
 *       START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY
 *
 *   Measured on 3 November 2026 on `mysql:8.0.36 --transaction-isolation=
 *   READ-COMMITTED`: deleting the first line alone made every snapshot stop
 *   being taken at one moment — a parent row saved into a table the snapshot
 *   had already read, and its child into one it had not, gave a snapshot
 *   holding the child and not the parent — and the snapshot still answered
 *   "success". On a server whose own level is REPEATABLE READ, which is MySQL's
 *   default and what THIS test runs on, the same deletion changes nothing and
 *   proof 11 stays green.
 *
 *   So this proof does not need a second server. It takes the isolation level
 *   away from the BACKUP'S OWN CONNECTION instead: section A shows, with the
 *   test's own two connections and none of the class's code, that doing so
 *   really does destroy the isolation; and section B shows that the portal
 *   then SAYS so, in its answer, in the manifest, and to whoever puts the
 *   snapshot back.
 *
 * WHAT IT CANNOT SHOW
 *   - That a real shared host behaves this way. Only a server actually set to
 *     READ COMMITTED proves that, and nothing in this repository runs one;
 *     `tools/audit-checks/check_snapshot_one_moment.py` is what stops the line
 *     being deleted.
 *   - Anything about MariaDB, which prints no warning when it ignores the
 *     phrase (measured on 11.4.13), so the portal's answer there is always
 *     "yes" and means only "nothing was said".
 *   - That the sentences read well. Nothing judges prose.
 */
function brs_proof29(): void
{
    $before = brs_fingerprint();

    // ---------------------------------------------------------------------
    // A. THE MECHANISM, measured by this test and not by the class. A
    //    consistent read hides a row another connection commits afterwards;
    //    a READ COMMITTED read does not.
    // ---------------------------------------------------------------------
    brs_sql('CREATE TABLE tblZzBrsMoment (id INT PRIMARY KEY, label VARCHAR(40) NOT NULL) ENGINE=InnoDB');
    $tried = [];
    foreach ([true, false] as $withTheLine) {
        $reader = brs_connect();
        $reader->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        if ($withTheLine === true) {
            $reader->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        $reader->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        // Committed by ANOTHER connection after the read began.
        brs_sql("INSERT INTO tblZzBrsMoment (id, label) VALUES (" . ($withTheLine === true ? 1 : 2) . ", 'later')");
        $sees = $reader->query('SELECT COUNT(*) FROM tblZzBrsMoment')->fetch_row()[0];
        $reader->query('ROLLBACK');
        $reader->close();
        $tried[$withTheLine === true ? 'with' : 'without'] = (int) $sees;
    }
    brs_check(
        $tried['with'] === 0,
        'with the isolation level set, a read begun before a row was saved does not see it',
        'it saw ' . $tried['with'] . ' row(s), so this test cannot tell a consistent read from an inconsistent one'
    );
    brs_check(
        $tried['without'] === 2,
        'WITHOUT it, on a connection whose session level is READ COMMITTED, the same read DOES see it '
        . '— which is the fault, and it means section B is not testing nothing',
        'it saw ' . $tried['without'] . ' row(s)'
    );
    brs_sql('DROP TABLE tblZzBrsMoment');

    // ---------------------------------------------------------------------
    // B. WHAT THE PORTAL SAYS. An ordinary snapshot, then one taken on a
    //    connection that cannot be given a consistent view.
    // ---------------------------------------------------------------------
    $good = brs_backup('p29-good')->snapshot('proof 29 good');
    if (brs_check(($good['success'] ?? false) === true, 'an ordinary snapshot is taken', brs_say($good)) === true) {
        brs_check(
            ($good['one_moment'] ?? '') === DbBackup::ONE_MOMENT_YES,
            'and its own answer is that it WAS read at one moment',
            brs_say($good['one_moment'] ?? null)
        );
        $manifest = json_decode((string) file_get_contents($good['directory'] . '/_manifest.json'), true);
        brs_check(
            ($manifest['one_moment'] ?? null) === DbBackup::ONE_MOMENT_YES,
            'the manifest on disk says so too, which is the only thing that reaches whoever puts it back',
            brs_say($manifest['one_moment'] ?? null)
        );
        brs_check(
            $good['warnings'] === [],
            'and NOTHING is said about it, because a reassurance printed on every snapshot is how a real '
            . 'warning stops being read',
            brs_say($good['warnings'])
        );
    }

    // 🎭 A connection that swallows the one statement that puts the isolation
    //    level right, on a session set to READ COMMITTED. Together those are
    //    exactly the state a host set to READ COMMITTED is in if that line is
    //    ever deleted — which is what this cannot otherwise reach on a server
    //    whose own level is REPEATABLE READ.
    $odd = brs_connect('', BrsNoLevel::class);
    $odd->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $root = Brs::$root . '/p29-bad';
    mkdir($root, 0750, true);
    $bad = (new DbBackup($odd, $root))->snapshot('proof 29 bad');
    if (brs_check(($bad['success'] ?? false) === true, 'a snapshot is still TAKEN when the database will not give one moment', brs_say($bad)) === true) {
        brs_check(
            ($bad['one_moment'] ?? '') === DbBackup::ONE_MOMENT_NO,
            'but its own answer is NO',
            brs_say($bad['one_moment'] ?? null)
        );
        $manifest = json_decode((string) file_get_contents($bad['directory'] . '/_manifest.json'), true);
        brs_check(
            ($manifest['one_moment'] ?? null) === DbBackup::ONE_MOMENT_NO,
            'the manifest on disk says no',
            brs_say($manifest['one_moment'] ?? null)
        );
        $said = implode(' ', $bad['warnings']);
        brs_check(
            str_contains($said, 'NOT read as one moment in time') === true,
            'and the person who took it is told so at once',
            brs_say($bad['warnings'])
        );

        // ⏪ AND THE RESTORE REPEATS IT. Whoever puts a backup back is not
        //    usually whoever took it, and may be reading one taken months ago
        //    by a job nobody watched.
        $rehearsal = (new DbBackup(brs_connect(), $root))->restoreAll((string) $bad['directory'], true);
        brs_check(
            ($rehearsal['success'] ?? false) === true,
            'such a snapshot is NOT refused — nothing about this stops a recovery being tried',
            brs_say($rehearsal)
        );
        brs_check(
            str_contains(implode(' ', $rehearsal['warnings']), 'says it was NOT read as one moment in time') === true,
            'and the rehearsal tells whoever is putting it back, in its own words',
            brs_say($rehearsal['warnings'])
        );
    }
    $odd->close();

    // ---------------------------------------------------------------------
    // C. A MANIFEST THAT NEVER LOOKED is a different fact from one that
    //    looked and could not tell, and must not be told as the same one.
    // ---------------------------------------------------------------------
    $dir      = (string) $good['directory'];
    $manifest = json_decode((string) file_get_contents($dir . '/_manifest.json'), true);
    unset($manifest['one_moment']);
    file_put_contents($dir . '/_manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    brs_check(
        DbBackup::oneMomentIn($manifest) === DbBackup::ONE_MOMENT_NOT_RECORDED,
        'a manifest with no answer at all reads as "not recorded", not as "cannot tell"',
        DbBackup::oneMomentIn($manifest)
    );
    $old = (new DbBackup(brs_connect(), Brs::$root . '/p29-good'))->restoreAll($dir, true);
    brs_check(
        str_contains(implode(' ', $old['warnings']), 'taken before snapshots recorded that') === true,
        'and putting such a snapshot back says it never looked, rather than claiming it could not tell',
        brs_say($old['warnings'])
    );
    brs_check(
        DbBackup::oneMomentIn(['one_moment' => 'something else']) === DbBackup::ONE_MOMENT_NOT_RECORDED,
        'a word a snapshot can never be written with is not trusted, and is never echoed back onto a page',
        DbBackup::oneMomentIn(['one_moment' => 'something else'])
    );

    // The five sentences, printed by CALLING THE REAL CODE rather than copied
    // here, and each required to be different from the others: #694's package
    // collected four wording faults inside one assembled sentence.
    $sentences = [];
    foreach ([DbBackup::ONE_MOMENT_YES, DbBackup::ONE_MOMENT_NO, DbBackup::ONE_MOMENT_CANNOT_TELL, DbBackup::ONE_MOMENT_NOT_RECORDED] as $word) {
        foreach ([false, true] as $restoring) {
            $sentences[$word . ($restoring === true ? '/restoring' : '/taking')] = DbBackup::oneMomentWarning($word, $restoring);
        }
    }
    $withWords = array_filter($sentences, static fn (string $s): bool => $s !== '');
    brs_check(
        count($withWords) === 5,
        'five of the eight (answer, who is reading) pairs have a sentence and three deliberately have none',
        brs_say(array_keys($withWords))
    );
    brs_check(
        count(array_unique($withWords)) === 5,
        'and no two of those five are the same words',
        brs_say($withWords)
    );
    brs_check(
        $sentences[DbBackup::ONE_MOMENT_YES . '/taking'] === '' && $sentences[DbBackup::ONE_MOMENT_YES . '/restoring'] === '',
        '"yes" says nothing at all, either way round',
        brs_say([$sentences[DbBackup::ONE_MOMENT_YES . '/taking'], $sentences[DbBackup::ONE_MOMENT_YES . '/restoring']])
    );
    brs_check(
        $sentences[DbBackup::ONE_MOMENT_NOT_RECORDED . '/taking'] === '',
        'and a snapshot being TAKEN can never answer "not recorded", so that pair says nothing either',
        brs_say($sentences[DbBackup::ONE_MOMENT_NOT_RECORDED . '/taking'])
    );

    // ---------------------------------------------------------------------
    // D. IS ANYTHING ACTUALLY CALLING THE SCHEDULED BACKUP JOB? (#581)
    //    A schedule nobody set up must not look like a schedule that is
    //    running. The note is a FILE and not a table, so that putting a
    //    snapshot back cannot make the portal claim the scheduler is working
    //    on a server where it has since stopped.
    // ---------------------------------------------------------------------
    $folder = Brs::$root . '/p29-schedule';
    mkdir($folder, 0750, true);
    $job = new DbBackup(brs_connect(), $folder);
    brs_check($job->scheduledCallLastSeen() === null, 'before anything has called the job, there is no evidence that anything has');
    brs_check($job->recordScheduledCall() === true, 'a call is written down');
    $seen = $job->scheduledCallLastSeen();
    brs_check($seen !== null && abs($seen - time()) <= 5, 'and read back as the moment it happened', brs_say($seen));
    brs_check(
        is_file($folder . '/.backup-run-last') === true && glob($folder . '/upgrade-*') === [],
        'the note is a file beside the snapshots, beginning with a dot, and nothing lists it as a snapshot'
    );
    file_put_contents($folder . '/.backup-run-last', "whenever\n");
    brs_check($job->scheduledCallLastSeen() === null, 'a note that does not hold a moment is no evidence, rather than a moment of zero');
    $noFolder = new DbBackup(brs_connect(), Brs::$root . '/p29-no-such-folder');
    brs_check(
        $noFolder->recordScheduledCall() === false && $noFolder->scheduledCallLastSeen() === null,
        'with no backups folder the call is not recorded, and the answer under-claims rather than over-claims'
    );

    $now = 1793000000;
    brs_check(DbBackup::scheduleIsRunning(null, $now) === false, 'nothing ever calling it is not "running"');
    brs_check(DbBackup::scheduleIsRunning($now - 3600, $now) === true, 'a call an hour ago is');
    brs_check(DbBackup::scheduleIsRunning($now - 86400 - 3600, $now) === true, 'and so is one yesterday, because one missed night must not read as "nothing is calling it"');
    brs_check(DbBackup::scheduleIsRunning($now - (3 * 86400), $now) === false, 'a call three days ago is not');
    brs_check(
        DbBackup::scheduleIsRunning($now + 99999, $now) === false,
        'and a note from the FUTURE is not evidence either — a clock put back, or a folder copied from another server'
    );

    $words = [];
    foreach (['off', 'daily'] as $frequency) {
        foreach ([null, $now - 3600, $now - (5 * 86400)] as $seenAt) {
            $words[$frequency . '/' . ($seenAt === null ? 'never' : (string) ($now - $seenAt))] =
                DbBackup::scheduleWords($frequency, $seenAt, $now);
        }
    }
    brs_check(count(array_filter($words)) === 6, 'all six (setting, evidence) pairs have a sentence', brs_say(array_keys(array_filter($words))));
    brs_check(count(array_unique($words)) === 6, 'and all six are different words', brs_say($words));
    brs_check(
        str_contains($words['daily/never'], 'NOTHING IS CALLING') === true,
        'the sentence for "set to daily, nothing has ever called it" says so plainly: that is the state every '
        . 'new installation is in, because the setting ships as daily',
        $words['daily/never']
    );
    brs_check(
        str_contains($words['off/3600'], 'IS calling') === true && str_contains($words['off/3600'], 'switched off') === true,
        'an installation that has chosen "off" is still told that its scheduler IS calling, so finding out does '
        . 'not mean switching backups on',
        $words['off/3600']
    );
    brs_check(
        str_contains($words['daily/432000'], 'HAS STOPPED') === true,
        'and a scheduler that was calling and has stopped is not reported as one that is calling',
        $words['daily/432000']
    );
    // ⚠️ COMPUTED, not asserted. The first version of this was a loop that
    //    added a FAILING check for each bad sentence and then an unconditional
    //    `brs_check(true, ...)` — a clause that cannot fail, which is the shape
    //    #694's package was caught by four times. Being CALLED and TAKING a
    //    backup are different things, and a sentence that blurred them would
    //    tell somebody their data was safe when it is not.
    $claimsABackup = [];
    foreach ($words as $where => $sentence) {
        if (str_contains($sentence, 'backup was taken') === true
            || str_contains($sentence, 'backup has been taken') === true
            || str_contains($sentence, 'is being taken every') === true
        ) {
            $claimsABackup[] = $where;
        }
    }
    brs_check(
        $claimsABackup === [],
        'and none of the six claims a BACKUP was taken: being called and taking one are different things, '
        . 'and the freshness of the backups is a separate question with its own answer',
        brs_say($claimsABackup)
    );

    brs_checkSame($before, 'the whole database is back to how this proof found it');
}

/**
 * PROOF 30 (#801, extended by #993). `tblTranslationUsage` counts, per
 * organisation per month, the translation requests made, and since #993 the
 * month's MONEY for every outside company (AI, translation, transcription,
 * texts) is `tblProviderSpend`, per organisation, service and currency; both
 * monthly limits read them. A restore used to put them back to the snapshot's
 * figures, so a backup from earlier in the month gave an organisation its
 * limit again. Now the CURRENT month's rows keep the larger figure per
 * organisation and per counter, per service and currency for the money;
 * earlier months come back as the snapshot has them. The proof's own
 * "pence" are US dollars' hundredths written as millionths in
 * `tblProviderSpend` (service translation), so every section below really
 * exercises the money record; section G adds the other services and a
 * second currency.
 *
 * Every figure is read back from the database over this test's own
 * connection. The made-up organisations need no `tblSites` row: the table has
 * no link to it, which is why a row of an organisation the snapshot does not
 * know is kept too (970303).
 */
function brs_proof30(): void
{
    require_once __DIR__ . '/../web/_core/Translation.php';
    $backup = brs_backup('p30');
    $before = brs_fingerprint();
    $month  = gmdate('Y-m-01');
    // The month before, worked out from the first of this one, so it is
    // never this month whatever day the test runs.
    $last   = (new DateTimeImmutable($month, new DateTimeZone('UTC')))->modify('-1 month')->format('Y-m-d');

    brs_check(
        $month === \Portal\Core\Translation::usageMonth(),
        'the restore\'s idea of "this month" is the same as the translation limits\' own (Translation::usageMonth())',
        $month . ' against ' . \Portal\Core\Translation::usageMonth()
    );

    /**
     * site => [calls, money] for one month, read back from the database. The money
     * is the translation service's US-dollar total in HUNDREDTHS of a dollar (the
     * table holds millionths; each figure here is written as hundredths x 10,000).
     */
    $figures = static function (string $which): array {
        $out  = [];
        $stmt = Brs::$writer->prepare('SELECT siteID, calls FROM tblTranslationUsage WHERE monthStartUtc = ? AND siteID BETWEEN 970301 AND 970309 ORDER BY siteID');
        $stmt->bind_param('s', $which);
        $stmt->execute();
        $result = $stmt->get_result();
        while (($row = $result->fetch_assoc()) !== null) {
            $out[(int) $row['siteID']] = [(int) $row['calls'], 0];
        }
        $stmt->close();
        $stmt = Brs::$writer->prepare(
            "SELECT siteID, costMillionths FROM tblProviderSpend WHERE monthStartUtc = ? AND service = 'translation' AND costCurrency = 'USD' AND siteID BETWEEN 970301 AND 970309 ORDER BY siteID"
        );
        $stmt->bind_param('s', $which);
        $stmt->execute();
        $result = $stmt->get_result();
        while (($row = $result->fetch_assoc()) !== null) {
            $site = (int) $row['siteID'];
            $out[$site] = [($out[$site][0] ?? 0), intdiv((int) $row['costMillionths'], 10000)];
        }
        $stmt->close();
        ksort($out);

        return $out;
    };
    $set = static function (string $which, int $site, int $calls, int $pence): void {
        $stmt = Brs::$writer->prepare(
            'INSERT INTO tblTranslationUsage (siteID, monthStartUtc, calls) VALUES (?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE calls = ?'
        );
        $stmt->bind_param('isii', $site, $which, $calls, $calls);
        $stmt->execute();
        $stmt->close();
        $stmt = Brs::$writer->prepare("DELETE FROM tblProviderSpend WHERE siteID = ? AND monthStartUtc = ? AND service = 'translation' AND costCurrency = 'USD'");
        $stmt->bind_param('is', $site, $which);
        $stmt->execute();
        $stmt->close();
        if ($pence > 0) {
            $millionths = $pence * 10000;
            $stmt = Brs::$writer->prepare(
                "INSERT INTO tblProviderSpend (siteID, monthStartUtc, service, costCurrency, costMillionths) VALUES (?, ?, 'translation', 'USD', ?)"
            );
            $stmt->bind_param('isi', $site, $which, $millionths);
            $stmt->execute();
            $stmt->close();
        }
    };

    // ---------------------------------------------------------------------
    // A. Earlier in the month: a snapshot.
    // ---------------------------------------------------------------------
    $set($month, 970301, 5, 100);
    $set($month, 970302, 2, 900);
    $set($last, 970301, 50, 50);
    $taken = $backup->snapshot('proof 30, earlier this month');
    if (brs_check($taken['success'] === true, 'a snapshot is taken with this month\'s and last month\'s counters in it', brs_say($taken)) === false) {
        return;
    }
    $dir = (string) $taken['directory'];

    // Since then: more requests by 970301 (both counters higher), 970302's
    // count LOWERED by hand while its money went up (each counter is judged
    // on its own), a new organisation 970303, and last month's figure changed.
    $set($month, 970301, 12, 300);
    $set($month, 970302, 1, 950);
    $set($month, 970303, 3, 0);
    $set($last, 970301, 99, 99);
    $live = [970301 => [12, 300], 970302 => [1, 950], 970303 => [3, 0]];

    // ---------------------------------------------------------------------
    // B. A rehearsal carries them and then undoes everything.
    // ---------------------------------------------------------------------
    $rehearsal = $backup->restoreAll($dir, true);
    brs_check(($rehearsal['success'] ?? false) === true, 'the rehearsal succeeds', brs_say($rehearsal));
    brs_check(
        str_contains(implode(' ', $rehearsal['warnings'] ?? []), 'would be higher before this restore than in the snapshot for 3 organisation(s). For each of those, the higher of the two figures would be kept') === true,
        'and says this month\'s figures for three organisations WOULD be kept',
        brs_say($rehearsal['warnings'] ?? [])
    );
    brs_check(
        $figures($month) === $live && $figures($last) === [970301 => [99, 99]],
        'and afterwards every figure is exactly as it was before the rehearsal',
        brs_say([$figures($month), $figures($last)])
    );

    // ---------------------------------------------------------------------
    // C. The restore: this month keeps the larger figure; last month is the
    //    snapshot's.
    // ---------------------------------------------------------------------
    $restored = $backup->restoreAll($dir);
    brs_check(($restored['success'] ?? false) === true, 'the restore succeeds', brs_say($restored));
    $now = $figures($month);
    brs_check(
        ($now[970301] ?? null) === [12, 300],
        'an organisation that made more requests since the snapshot keeps its HIGHER figures (12 requests, 300p): the counter does not go down',
        brs_say($now)
    );
    brs_check(
        ($now[970302] ?? null) === [2, 950],
        'each counter is judged on its own: the snapshot\'s larger request count (2) and the live larger money (950p)',
        brs_say($now)
    );
    brs_check(
        ($now[970303] ?? null) === [3, 0],
        'an organisation the snapshot had no row for keeps the row it has now',
        brs_say($now)
    );
    brs_check(
        $figures($last) === [970301 => [50, 50]],
        'last month comes back exactly as the snapshot has it (50, 50), not the later 99',
        brs_say($figures($last))
    );
    brs_check(
        str_contains(implode(' ', $restored['warnings'] ?? []), 'were higher before this restore than in the snapshot for 3 organisation(s). For each of those, the higher of the two figures was kept') === true,
        'and the restore says so, with the number of organisations',
        brs_say($restored['warnings'] ?? [])
    );

    // ---------------------------------------------------------------------
    // D. When the live figures are LOWER (this month's rows all gone), the
    //    snapshot's come back and nothing is said about translation.
    // ---------------------------------------------------------------------
    Brs::$writer->query('DELETE FROM tblTranslationUsage WHERE siteID BETWEEN 970301 AND 970309');
    Brs::$writer->query('DELETE FROM tblProviderSpend WHERE siteID BETWEEN 970301 AND 970309');
    $again = $backup->restoreAll($dir);
    brs_check(
        ($again['success'] ?? false) === true && $figures($month) === [970301 => [5, 100], 970302 => [2, 900]],
        'with nothing larger to keep, the snapshot\'s own figures come back',
        brs_say([$again['error'] ?? '', $figures($month)])
    );
    brs_check(
        str_contains(implode(' ', $again['warnings'] ?? []), 'figures for outside companies') === false,
        'and nothing is said about the figures for outside companies, because nothing was kept',
        brs_say($again['warnings'] ?? [])
    );

    // ---------------------------------------------------------------------
    // E. Putting back ONLY the counters' table does the same.
    // ---------------------------------------------------------------------
    $set($month, 970301, 20, 400);
    $one = $backup->restoreTable($dir, 'tblTranslationUsage');
    brs_check(
        ($one['success'] ?? false) === true && ($figures($month)[970301] ?? null) === [20, 400] && ($figures($month)[970302] ?? null) === [2, 900],
        'a one-table restore of the counters keeps this month\'s higher figure (20, 400p) too',
        brs_say([$one, $figures($month)])
    );
    brs_check(
        str_contains((string) ($one['notice'] ?? ''), 'were higher before this restore than in the snapshot for 1 organisation(s)') === true,
        'and says so in its notice',
        brs_say($one['notice'] ?? null)
    );

    // ---------------------------------------------------------------------
    // F. WHEN THE CARRY FAILS (round 2 of the independent check: the
    //    "restore says so" path was tested by nothing, and a deadlock was
    //    being carried on from although it ends the whole transaction). A
    //    connection that fails one statement of the carry with a chosen
    //    database error number (BrsUsageFault). 970301 is at 20/400 now and
    //    the snapshot holds 5/100, so a working carry would keep 20/400.
    // ---------------------------------------------------------------------
    $failSentence = 'be sure of keeping this month\'s figures for outside companies';
    foreach ([['read', 1146], ['write', 1644]] as [$where, $code]) {
        BrsUsageFault::$where = $where;
        BrsUsageFault::$code  = $code;
        $faulty = brs_backup('p30', brs_connect('', BrsUsageFault::class))->restoreAll($dir);
        BrsUsageFault::$where = '';
        brs_check(
            ($faulty['success'] ?? false) === true
                && str_contains(implode(' ', $faulty['warnings'] ?? []), 'This restore could not ' . $failSentence) === true,
            'when the carry\'s ' . strtoupper($where) . ' fails with an error that undoes only its own statement (' . $code
                . '), the restore goes on AND SAYS the figures may be the snapshot\'s',
            brs_say([$faulty['error'] ?? '', $faulty['warnings'] ?? []])
        );
        brs_check(
            ($figures($month)[970301] ?? null) === [5, 100],
            '…and the figures really are the snapshot\'s, which is what that sentence warns of',
            brs_say($figures($month))
        );
        $set($month, 970301, 20, 400);
    }
    $beforeFatal = $figures($month);
    foreach ([['read', 1213], ['write', 1213], ['write', 2013]] as [$where, $code]) {
        BrsUsageFault::$where = $where;
        BrsUsageFault::$code  = $code;
        $stopped = brs_backup('p30', brs_connect('', BrsUsageFault::class))->restoreAll($dir);
        BrsUsageFault::$where = '';
        brs_check(
            ($stopped['success'] ?? true) === false
                && str_contains((string) ($stopped['error'] ?? ''), 'error number ' . $code) === true
                && $figures($month) === $beforeFatal,
            'a ' . ($code === 1213 ? 'DEADLOCK' : 'lost connection') . ' (' . $code . ') during the carry\'s ' . $where
                . ' STOPS the restore and undoes it, because after it the transaction may already be gone; nothing is left changed',
            brs_say([$stopped['error'] ?? '', $figures($month)])
        );
    }

    // ---------------------------------------------------------------------
    // G. The month's MONEY for every service and currency (#993). Written
    //    directly, because section A-F use one service and one currency. The
    //    snapshot holds AI at $1.00 and texts at EUR 0.40 for 970304; since
    //    then AI went UP to $5.00 and a THIRD figure (AI in euros) appeared;
    //    for 970305 the live figure is LOWER than the snapshot's.
    // ---------------------------------------------------------------------
    Brs::$writer->query('DELETE FROM tblTranslationUsage WHERE siteID BETWEEN 970301 AND 970309');
    Brs::$writer->query('DELETE FROM tblProviderSpend WHERE siteID BETWEEN 970301 AND 970309');
    $money = static function (string $which): array {
        $out  = [];
        $stmt = Brs::$writer->prepare('SELECT siteID, service, costCurrency, costMillionths FROM tblProviderSpend WHERE monthStartUtc = ? AND siteID BETWEEN 970301 AND 970309 ORDER BY siteID, service, costCurrency');
        $stmt->bind_param('s', $which);
        $stmt->execute();
        $result = $stmt->get_result();
        while (($row = $result->fetch_assoc()) !== null) {
            $out[] = (int) $row['siteID'] . ':' . $row['service'] . ':' . $row['costCurrency'] . '=' . (int) $row['costMillionths'];
        }
        $stmt->close();

        return $out;
    };
    $put = static function (string $which, int $site, string $service, string $code, int $millionths): void {
        $stmt = Brs::$writer->prepare(
            'INSERT INTO tblProviderSpend (siteID, monthStartUtc, service, costCurrency, costMillionths) VALUES (?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE costMillionths = ?'
        );
        $stmt->bind_param('isssii', $site, $which, $service, $code, $millionths, $millionths);
        $stmt->execute();
        $stmt->close();
    };
    $put($month, 970304, 'ai', 'USD', 1000000);
    $put($month, 970304, 'sms', 'EUR', 400000);
    $put($month, 970305, 'transcription', 'USD', 900000);
    $put($last, 970304, 'ai', 'USD', 7000000);
    $takenG = $backup->snapshot('proof 30 G, earlier this month');
    if (brs_check($takenG['success'] === true, 'a snapshot is taken with this month\'s money for several services and currencies', brs_say($takenG)) === false) {
        return;
    }
    $dirG = (string) $takenG['directory'];
    $put($month, 970304, 'ai', 'USD', 5000000);        // went UP: must be kept
    $put($month, 970304, 'ai', 'EUR', 250000);         // a new currency the snapshot never had: kept
    $put($month, 970305, 'transcription', 'USD', 100000);   // went DOWN (hand edit): the snapshot's larger figure wins
    $put($last, 970304, 'ai', 'USD', 9999999);         // last month: the snapshot's figure comes back
    $restoredG = $backup->restoreAll($dirG);
    brs_check(
        ($restoredG['success'] ?? false) === true && $money($month) === [
            '970304:ai:EUR=250000', '970304:ai:USD=5000000', '970304:sms:EUR=400000', '970305:transcription:USD=900000',
        ],
        'the money is carried per organisation, SERVICE and CURRENCY, taking the larger figure each time: AI in dollars keeps the live $5.00, AI in euros (a currency the snapshot never had) is kept, texts in euros come back from the snapshot, and a LOWER live figure is replaced by the snapshot\'s larger one',
        brs_say([$restoredG['error'] ?? '', $money($month)])
    );
    brs_check(
        $money($last) === ['970304:ai:USD=7000000'],
        'last month\'s money comes back exactly as the snapshot has it, not the later 9,999,999',
        brs_say($money($last))
    );
    brs_check(
        str_contains(implode(' ', $restoredG['warnings'] ?? []), 'figures for outside companies') === true,
        'and the restore says the month\'s figures for outside companies were kept (for 970304 and 970305: two organisations)',
        brs_say($restoredG['warnings'] ?? [])
    );
    // An ERASURE (not a restore) must not lower the month either: the record names nobody.
    $beforeErase = $money($month);
    Brs::$writer->query('DELETE FROM tblAiUsage WHERE siteID = 970304');
    Brs::$writer->query('DELETE FROM tblSmsMessage WHERE siteID = 970304');
    brs_check($money($month) === $beforeErase, 'deleting an organisation\'s AI and text rows, as an erasure does, leaves the month\'s money exactly as it was');
    $oneT = $backup->restoreTable($dirG, 'tblProviderSpend');
    brs_check(
        ($oneT['success'] ?? false) === true && $money($month) === $beforeErase,
        'a one-table restore of the money record keeps the larger figures too',
        brs_say([$oneT, $money($month)])
    );

    Brs::$writer->query('DELETE FROM tblTranslationUsage WHERE siteID BETWEEN 970301 AND 970309');
    Brs::$writer->query('DELETE FROM tblProviderSpend WHERE siteID BETWEEN 970301 AND 970309');
    brs_checkSame($before, 'the whole database is back to how this proof found it');
}

/**
 * A connection that cannot be given the isolation level a consistent read
 * needs: the one statement that asks for it is swallowed and answers yes.
 * Everything else is the real thing.
 *
 * This is how proof 29 reaches, on a server whose own level is REPEATABLE
 * READ, the state a host set to READ COMMITTED is in when that line is
 * missing. Nothing in a real database can be made to behave this way on
 * demand, which is the same reason BrsNoUndo and BrsOddDb exist.
 */
final class BrsNoLevel extends mysqli
{
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        if (str_starts_with($query, 'SET TRANSACTION ISOLATION LEVEL') === true) {
            return true;
        }
        return parent::query($query, $result_mode);
    }
}

/**
 * A connection that fails ONE statement of the translation-counter carry
 * (#801, proof 30 section F), with the database error number the test
 * chooses, exactly as mysqli under strict reporting throws it. Everything
 * else is the real thing.
 *
 * `$where` is 'read' (the carry's read of this month's rows, before anything
 * is emptied) or 'write' (its INSERT ... GREATEST after every table is back).
 * A deadlock (1213) cannot be provoked on demand in one process, so it is
 * SIMULATED here: what this proves is the RULE - that such a number stops
 * the restore - not InnoDB's behaviour, which the independent check measured.
 */
final class BrsUsageFault extends mysqli
{
    public static string $where = '';
    public static int $code = 0;

    public function prepare(string $query): mysqli_stmt|false
    {
        $isRead  = str_starts_with($query, 'SELECT `siteID`, `calls` FROM `tblTranslationUsage`');
        $isWrite = str_starts_with($query, 'INSERT INTO `tblTranslationUsage`') && str_contains($query, 'GREATEST');
        if ((self::$where === 'read' && $isRead === true) || (self::$where === 'write' && $isWrite === true)) {
            throw new mysqli_sql_exception('planted by proof 30', self::$code);
        }
        return parent::prepare($query);
    }
}

mkdir(Brs::$root, 0750, true);
Brs::$root    = (string) realpath(Brs::$root);
// The scratch folder holds whole copies of the database, so it is removed
// however the run ends: at the end, on a refusal, or on a crash. (The first
// version removed it only at the end, and five were left behind by runs that
// stopped early.) What this cannot survive is the process being killed.
register_shutdown_function(static function (): void {
    brs_removeFolder(Brs::$root);
});

/**
 * 31 — a snapshot taken BEFORE migration 290 puts NO remembered map answer
 * back (#1037 round 3, D-183).
 *
 * Before migration 290 a cache row had no `addressKind` and was keyed with a
 * PLAIN SHA-256. Put back onto a database that has run 290, each such row
 * would take the column's default, `home`, while keeping that plain key — a
 * home row under an unsalted fingerprint, which D-183 rules out by name. The
 * table is only a cache, so the restore leaves it EMPTY and says so, on a whole
 * restore, on its rehearsal, and on a one-table restore. (The removed text
 * columns are REMOVED_COLUMNS' business and are not what this proves.)
 *
 * And it must not go too far (#1037 round 4): a snapshot taken AFTER 290 puts
 * every row back, kind and all, with no such warning (step 6). Nothing held
 * that direction before, so a rule leaving EVERY snapshot's cache empty passed.
 *
 * It changes the shape of a table on the way, so it takes a snapshot of the
 * starting state first and puts THAT back at the end, whatever happened.
 */
function brs_proof31(): void
{
    $backup = brs_backup('p31');
    $start  = $backup->snapshot('proof 31, the starting state');
    if (brs_check($start['success'] === true, 'the starting state is saved, to be put back at the end', brs_say($start)) === false) {
        return;
    }
    $rows  = static fn (): int => (int) Brs::$writer->query('SELECT COUNT(*) FROM tblGeocodeCache')->fetch_row()[0];
    $homes = static fn (): int => (int) Brs::$writer->query("SELECT COUNT(*) FROM tblGeocodeCache WHERE addressKind = 'home'")->fetch_row()[0];
    $says  = static fn (array $r): bool => str_contains(json_encode($r, JSON_UNESCAPED_UNICODE) ?: '', 'taken before the portal recorded whether each address is somebody');

    try {
        // 1. The cache as it was before migration 290: no addressKind, the two
        //    text columns, and two rows keyed the old, plain way.
        brs_sql(
            'DELETE FROM tblGeocodeCache',
            'ALTER TABLE tblGeocodeCache DROP COLUMN addressKind',
            "ALTER TABLE tblGeocodeCache ADD COLUMN queryText VARCHAR(500) NOT NULL DEFAULT '' AFTER direction",
            'ALTER TABLE tblGeocodeCache ADD COLUMN formatted VARCHAR(500) DEFAULT NULL AFTER longitude',
            "INSERT INTO tblGeocodeCache (queryHash, direction, queryText, latitude, longitude, formatted, provider) VALUES "
            . "(SHA2('forward|[\"\",\"1 brs home lane\"]', 256), 'forward', '1 Brs Home Lane', 52.2053, 0.1218, '1 Brs Home Lane, Town', 'nominatim'), "
            . "(SHA2('forward|[\"\",\"2 brs home lane\"]', 256), 'forward', '2 Brs Home Lane', 52.2054, 0.1219, NULL, 'nominatim')"
        );
        $older = $backup->snapshot('proof 31, before migration 290');
        if (brs_check($older['success'] === true, 'a snapshot is taken of a cache that has not run migration 290 (two rows, no addressKind)', brs_say($older)) === false) {
            return;
        }

        // 2. The upgrade, then a new answer remembered the new way.
        brs_runMigration('290_geocode_cache_keeps_no_address.sql');
        brs_sql("INSERT INTO tblGeocodeCache (queryHash, direction, latitude, longitude, provider, addressKind) VALUES (REPEAT('e', 64), 'forward', 1.5, 2.5, 'nominatim', 'public')");
        brs_check($rows() === 1, 'migration 290 runs: the two old rows are gone and one new row is there', 'rows: ' . $rows());

        // 3. The rehearsal says what a restore WOULD do, and changes nothing.
        $rehearsed = $backup->restoreAll($older['directory'], true);
        brs_check(
            $rehearsed['success'] === true && $says($rehearsed) === true && str_contains(json_encode($rehearsed) ?: '', 'would be put back') && $rows() === 1,
            'the rehearsal says none of the old snapshot\'s remembered map answers would be put back, and changes nothing',
            brs_say($rehearsed) . '; rows: ' . $rows()
        );

        // 4. The whole restore: the cache is left EMPTY, and the answer says so.
        $restored = $backup->restoreAll($older['directory'], false);
        brs_check($restored['success'] === true, 'the snapshot taken before migration 290 is put back onto the database that has run it', brs_say($restored));
        brs_check(
            $rows() === 0 && $homes() === 0,
            'THE POINT: none of its two rows is put back, so no row comes back marked a home under the old plain key (D-183)',
            'rows: ' . $rows() . '; home rows: ' . $homes()
        );
        brs_check($says($restored) === true, '...and the restore\'s answer says so, and why (it is only a cache)', brs_say($restored));

        // 5. One table on its own: the same.
        brs_sql("INSERT INTO tblGeocodeCache (queryHash, direction, latitude, longitude, provider, addressKind) VALUES (REPEAT('f', 64), 'forward', 1.5, 2.5, 'nominatim', 'home')");
        $one = $backup->restoreTable($older['directory'], 'tblGeocodeCache');
        brs_check(
            $one['success'] === true && $rows() === 0 && $says($one) === true,
            'putting that one table back on its own leaves it empty too, and says so',
            brs_say($one) . '; rows: ' . $rows()
        );

        // 6. #1037 round 4: the OTHER direction, which nothing held. A snapshot
        //    taken AFTER migration 290 already records each row's kind, so its
        //    rows must all come back and nothing may be said about an old
        //    shape. With leftEmptyForOldShape() reading only "does the database
        //    have addressKind" (planted, measured), steps 1-5 stayed green and
        //    every snapshot's cache came back empty; these go red.
        brs_sql(
            'DELETE FROM tblGeocodeCache',
            "INSERT INTO tblGeocodeCache (queryHash, direction, latitude, longitude, provider, addressKind) VALUES "
            . "(REPEAT('a', 64), 'forward', 1.5, 2.5, 'nominatim', 'home'), "
            . "(REPEAT('b', 64), 'forward', 3.5, 4.5, 'google', 'public')"
        );
        $newer = $backup->snapshot('proof 31, after migration 290');
        if (brs_check($newer['success'] === true, 'a snapshot is taken of a cache that has run migration 290 (two rows, one home and one public)', brs_say($newer)) === false) {
            return;
        }
        $kinds = static fn (): string => (string) Brs::$writer->query("SELECT GROUP_CONCAT(CONCAT(queryHash, ':', addressKind) ORDER BY queryHash) FROM tblGeocodeCache")->fetch_row()[0];
        $want  = str_repeat('a', 64) . ':home,' . str_repeat('b', 64) . ':public';
        brs_sql('DELETE FROM tblGeocodeCache');
        $whole = $backup->restoreAll($newer['directory'], false);
        brs_check(
            $whole['success'] === true && $kinds() === $want && $says($whole) === false,
            'putting back a snapshot taken AFTER migration 290 brings back both rows with their own kinds, and says nothing about an old shape',
            brs_say($whole) . '; rows: ' . $kinds()
        );
        brs_sql('DELETE FROM tblGeocodeCache');
        $oneNew = $backup->restoreTable($newer['directory'], 'tblGeocodeCache');
        brs_check(
            $oneNew['success'] === true && $kinds() === $want && $says($oneNew) === false,
            '...and so does putting that one table back on its own',
            brs_say($oneNew) . '; rows: ' . $kinds()
        );
    } finally {
        // Whatever happened: the table's shape as migration 290 leaves it, then the starting state.
        brs_runMigration('290_geocode_cache_keeps_no_address.sql');
        $back = $backup->restoreAll($start['directory'], false);
        brs_check($back['success'] === true, 'the starting state is put back', brs_say($back));
    }
}

/**
 * PROOF 32 (#1137). A whole-database restore ends every session: at its end,
 * inside its own transaction, every account's `signInVersion` moves by a fresh
 * random amount (Auth::endEverySessionAfterRestore()). A session carries the
 * number it was stamped with, so every session in existence then carries a
 * number no account holds and is ended on its next request. This exists
 * because a restore can hand account 1 to a different person while the old
 * session still says "account 1, number 0".
 *
 * A. a real restore moves EVERY account's number, to a value that is neither
 *    its old value nor the snapshot's (so a session stamped with either is
 *    ended);
 * B. a rehearsal ("check only") leaves every number exactly as it was;
 * C. a restore of ONE table cannot replace `tblUsers` (refused), so it moves
 *    nobody's number and the gap cannot open that way;
 * D. two real restores give two different results (a number never comes back).
 *
 * WHAT IT CANNOT SHOW: that the old session cookie is refused; that is driven
 * over HTTP by part R of tools/sign-in-limits-selftest.php.
 */
function brs_proof32(): void
{
    $backup = brs_backup('p32');
    $numbers = static function (): array {
        $out = [];
        $rs  = Brs::$writer->query('SELECT `userID`, `signInVersion` FROM `tblUsers` ORDER BY `userID`');
        while (($row = $rs->fetch_assoc()) !== null) {
            $out[(int) $row['userID']] = (int) $row['signInVersion'];
        }
        $rs->free();

        return $out;
    };

    // The fresh database holds no accounts: two made-up ones, one carrying a
    // known number. The proof's own end removes them again (the restores put
    // them back, so the starting-state comparison needs them gone).
    $stamp = 777;
    Brs::$writer->query("INSERT INTO `tblUsers` (`userID`, `emailAddress`, `signInVersion`) VALUES (970901, 'p32-a@example.invalid', " . $stamp . "), (970902, 'p32-b@example.invalid', 0)");
    // #1269: a remembered device in the snapshot, not cancelled.
    Brs::$writer->query("INSERT INTO `tblTrustedDevices` (`userID`, `tokenHash`, `createdAt`, `lastSeenAt`, `expiresAt`) "
        . "VALUES (970901, REPEAT('a', 64), '2026-01-01 10:00:00', '2026-01-02 10:00:00', '2099-01-01 00:00:00')");
    $device = static fn (): array => (array) Brs::$writer->query('SELECT `revokedAt`, `lastSeenAt` FROM `tblTrustedDevices` WHERE `userID` = 970901')->fetch_assoc();
    $inSnapshot = $numbers();
    if (brs_check($inSnapshot !== [] && in_array($stamp, $inSnapshot, true) === true, 'premise: an account carries a known number and the snapshot will hold it', brs_say($inSnapshot)) === false) {
        return;
    }
    $taken = $backup->snapshot('proof 32');
    if (brs_check($taken['success'] === true, 'a snapshot is taken', brs_say($taken)) === false) {
        return;
    }
    $dir = (string) $taken['directory'];

    // The live number moves on after the snapshot, so "snapshot's value" and
    // "value before the restore" are two different things.
    Brs::$writer->query('UPDATE `tblUsers` SET `signInVersion` = `signInVersion` + 5');
    $beforeRestore = $numbers();

    // B first: the rehearsal changes nothing.
    $rehearsal = $backup->restoreAll($dir, true);
    brs_check(($rehearsal['success'] ?? false) === true, 'the rehearsal succeeds', brs_say($rehearsal));
    brs_check($numbers() === $beforeRestore, 'B. a rehearsal leaves every account\'s sign-in number exactly as it was', brs_say([$beforeRestore, $numbers()]));
    brs_check(array_key_exists('revokedAt', $device()) === true && $device()['revokedAt'] === null, 'B. and leaves a remembered device as it was (#1269)', brs_say($device()));

    // C: one table.
    $one = $backup->restoreTable($dir, 'tblUsers');
    brs_check(($one['success'] ?? true) === false, 'C. restoring tblUsers alone is refused (other tables point at it)', brs_say($one));
    brs_check($numbers() === $beforeRestore, 'C. and the refused one-table restore moved nobody\'s number', brs_say([$beforeRestore, $numbers()]));

    // A: a real restore.
    $real = $backup->restoreAll($dir);
    if (brs_check(($real['success'] ?? false) === true, 'the real restore succeeds', brs_say($real)) === false) {
        return;
    }
    brs_check(($real['sessions_ended'] ?? null) === true, 'and says every session was ended', brs_say($real));
    brs_check(($device()['revokedAt'] ?? null) !== null, 'A. the restored remembered device is cancelled, so the two-step code is asked again (#1269)', brs_say($device()));
    brs_check(($device()['lastSeenAt'] ?? null) === '2026-01-02 10:00:00', 'A. and cancelling it did not restart its "last seen" clock', brs_say($device()));
    $onlyDevices = $backup->restoreTable($dir, 'tblTrustedDevices');
    brs_check(($onlyDevices['success'] ?? true) === false && ($device()['revokedAt'] ?? null) !== null, 'C. restoring tblTrustedDevices alone is refused, so a cancelled device stays cancelled (#1269)', brs_say($onlyDevices));
    $afterOne = $numbers();
    $bad = [];
    foreach ($afterOne as $id => $value) {
        // Neither the live number from before, nor the snapshot's own number.
        if ($value === ($beforeRestore[$id] ?? null) || $value === ($inSnapshot[$id] ?? null)) {
            $bad[] = $id;
        }
    }
    brs_check($afterOne !== [] && $bad === [], 'A. every account\'s number now differs from its number before the restore AND from the snapshot\'s', 'accounts still matching: ' . implode(',', $bad));
    brs_check(array_keys($afterOne) === array_keys($inSnapshot), 'A. and the same accounts exist (the restore put the snapshot\'s accounts back)', brs_say([array_keys($afterOne), array_keys($inSnapshot)]));

    // D: again, from the same snapshot.
    $again = $backup->restoreAll($dir);
    brs_check(($again['success'] ?? false) === true, 'a second real restore succeeds', brs_say($again));
    $afterTwo = $numbers();
    $same = [];
    foreach ($afterTwo as $id => $value) {
        if ($value === ($afterOne[$id] ?? null)) {
            $same[] = $id;
        }
    }
    brs_check($same === [], 'D. a second restore of the same snapshot gives every account yet another number', 'accounts repeating: ' . implode(',', $same));
    Brs::$writer->query('DELETE FROM `tblTrustedDevices` WHERE `userID` = 970901');
    Brs::$writer->query('DELETE FROM `tblUsers` WHERE `userID` IN (970901, 970902)');
}

/**
 * PROOF 34 (D-303). The portal upgrades itself, so a restore of the database
 * as it was before an upgrade must say "do not do that again": otherwise the
 * restore is undone by the next page anybody opens. A restore of a database at
 * these files' version must say nothing.
 *
 * WHAT IT CANNOT SHOW: that the held state stops the run; that is
 * tools/upgrade-pages-selftest.php.
 */
function brs_proof34(): void
{
    if (defined('PORTAL_VERSION') === false) {
        define('PORTAL_VERSION', '9.9.9');
    }
    if (defined('PORTAL_ROOT') === false) {
        define('PORTAL_ROOT', realpath(__DIR__ . '/../web'));
    }
    $backup = brs_backup('p34');
    $w      = Brs::$writer;
    $value  = static function (string $key) use ($w): ?string {
        $row = $w->query("SELECT `settingValue` FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` = '" . $key . "'")->fetch_row();
        return $row === null ? null : (string) $row[0];
    };
    // A row that is already there is changed in place and put back with its
    // own `updatedAt`: the test's end compares every value of every table.
    $row = static function (string $key) use ($w): ?array {
        return $w->query("SELECT `settingID`, `settingValue`, `updatedAt` FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` = '" . $key . "'")->fetch_assoc();
    };
    $put = static function (string $key, ?string $new) use ($w, $row): void {
        if ($new === null) {
            $w->query("DELETE FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` = '" . $key . "'");
        } elseif ($row($key) === null) {
            $w->prepare("INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`) VALUES (NULL, '" . $key . "', ?)")->execute([$new]);
        } else {
            $w->prepare("UPDATE `tblSettings` SET `settingValue` = ? WHERE `siteID` IS NULL AND `settingKey` = '" . $key . "'")->execute([$new]);
        }
    };
    $was = [];
    foreach (['portal.installed_version', 'portal.schema_newest', 'portal.upgrade.auto_state'] as $key) {
        $was[$key] = $row($key);
    }
    $put('portal.schema_newest', null);
    foreach (['1.0.0' => true, '9.9.9' => false] as $inSnapshot => $held) {
        $put('portal.installed_version', (string) $inSnapshot);
        $put('portal.upgrade.auto_state', null);
        $taken = $backup->snapshot('proof 34');
        if (brs_check($taken['success'] === true, 'a snapshot of a database at version ' . $inSnapshot . ' is taken', brs_say($taken)) === false) {
            break;
        }
        $put('portal.installed_version', '9.9.9');
        $put('portal.upgrade.auto_state', null);
        $real  = $backup->restoreAll((string) $taken['directory']);
        $state = (array) json_decode((string) $value('portal.upgrade.auto_state'), true);
        brs_check(
            ($real['success'] ?? false) === true && (($state['outcome'] ?? '') === 'restored') === $held,
            $held === true
                ? 'after restoring an OLDER database the portal is told not to upgrade it by itself'
                : 'after restoring a database at these files\' version nothing is held',
            brs_say([$real['success'] ?? null, $state])
        );
    }
    foreach ($was as $key => $old) {
        if ($old === null) {
            $put($key, null);
        } elseif ($row($key) === null) {
            $w->prepare("INSERT INTO `tblSettings` (`settingID`, `siteID`, `settingKey`, `settingValue`, `updatedAt`) VALUES (?, NULL, '" . $key . "', ?, ?)")
                ->execute([$old['settingID'], $old['settingValue'], $old['updatedAt']]);
        } else {
            $w->prepare("UPDATE `tblSettings` SET `settingValue` = ?, `updatedAt` = ? WHERE `settingID` = ?")
                ->execute([$old['settingValue'], $old['updatedAt'], $old['settingID']]);
        }
    }
}

/**
 * PROOF 35 (#1224). A restore never e-mails an announcement by itself.
 *
 * A snapshot taken before an announcement's e-mails went brings the row back
 * with `emailedAt` empty, and the mail job would send it to every member a
 * second time. So a restore empties `emailLiveAt` (no stamp, never due) on
 * every restored row that is ticked and unsent, and says how many published
 * ones that was and how to send one.
 *
 * WHY A FULL-DATABASE COMPARISON LEAVES `tblAnnouncements` OUT HERE: this is
 * the one table the restore now changes on purpose, so its rows are read
 * column by column below instead. No other proof makes an announcement, so
 * their comparisons are unaffected.
 *
 * ALSO: a database that has not had migration 524 (no `emailLiveAt`) is still
 * restored, whole and by one table, with nothing said.
 */
function brs_proof35(): void
{
    $backup = brs_backup('p35');
    $w      = Brs::$writer;
    $rows   = static function () use ($w): array {
        $out = [];
        $rs  = $w->query('SELECT `announcementID`, `emailMembers`, `emailLiveAt`, `emailedAt`, `updatedAt` FROM `tblAnnouncements` '
            . 'WHERE `announcementID` >= 970000 ORDER BY `announcementID`');
        while (($row = $rs->fetch_assoc()) !== null) {
            $out[(int) $row['announcementID']] = $row;
        }

        return $out;
    };
    $stamps = static fn (): array => array_map(static fn (array $r): ?string => $r['emailLiveAt'], $rows());
    // 970951 waiting to go; 970952 already e-mailed; 970953 not ticked;
    // 970954 a ticked draft never stamped; 970955 deleted while waiting.
    foreach ([
        970951 => [1, 0, 1, "'2026-01-02 09:00:00'", 'NULL'],
        970952 => [1, 0, 1, "'2026-01-02 09:00:00'", "'2026-01-02 09:05:00'"],
        970953 => [1, 0, 0, "'2026-01-02 09:00:00'", 'NULL'],
        970954 => [0, 0, 1, 'NULL', 'NULL'],
        970955 => [1, 1, 1, "'2026-01-02 09:00:00'", 'NULL'],
    ] as $id => [$published, $deleted, $ticked, $live, $sent]) {
        $w->query('INSERT INTO `tblAnnouncements` (`announcementID`, `siteID`, `title`, `slug`, `body`, `isPublished`, `isDeleted`, '
            . '`emailMembers`, `emailLiveAt`, `emailedAt`, `createdAt`, `updatedAt`) VALUES (' . $id . ", 1, 'Proof 35', 'brs-p35-" . $id
            . "', 'Body', " . $published . ', ' . $deleted . ', ' . $ticked . ', ' . $live . ', ' . $sent . ", '2026-01-01 09:00:00', '2026-01-01 09:00:00')");
    }
    $inSnapshot = $rows();
    $everything = brs_fingerprint();
    $taken      = $backup->snapshot('proof 35');
    if (brs_check($taken['success'] === true && count($inSnapshot) === 5, 'a snapshot is taken with the five announcements', brs_say($taken)) === false) {
        return;
    }
    $dir   = (string) $taken['directory'];
    $held  = [970951 => null, 970952 => '2026-01-02 09:00:00', 970953 => '2026-01-02 09:00:00', 970954 => null, 970955 => null];
    $said  = static function (string $text): bool {
        return str_contains($text, '1 announcement ') && str_contains($text, 'untick') && str_contains($text, 'save');
    };
    $others = static fn (): string => brs_differences(array_diff_key($everything, ['tblAnnouncements' => 1]), brs_fingerprint(['tblAnnouncements']));

    $rehearsal = $backup->restoreAll($dir, true);
    $words     = implode(' | ', (array) ($rehearsal['warnings'] ?? []));
    brs_check(($rehearsal['success'] ?? false) === true && $said($words) === true && str_contains($words, 'would be') === true,
        'the rehearsal says one announcement would be held, and how to send it', brs_say($rehearsal));
    brs_checkSame($everything, 'and the rehearsal changed nothing');

    $real  = $backup->restoreAll($dir);
    $words = implode(' | ', (array) ($real['warnings'] ?? []));
    brs_check(($real['success'] ?? false) === true && $said($words) === true && str_contains($words, 'has been HELD') === true,
        'a whole restore says one announcement has been held, and how to send it', brs_say($real));
    brs_check($stamps() === $held, 'every ticked, unsent announcement has lost its stamp; a sent one and an unticked one keep theirs', brs_say($stamps()));
    brs_check(array_column($rows(), 'updatedAt') === array_column($inSnapshot, 'updatedAt'), 'and no "last changed" moment moved', brs_say($rows()));
    brs_check($others() === '', 'and every other table is as it was', $others());

    $w->query('UPDATE `tblAnnouncements` SET `emailLiveAt` = NULL WHERE `announcementID` >= 970000');
    $one = $backup->restoreTable($dir, 'tblAnnouncements');
    brs_check(($one['success'] ?? false) === true && $said((string) ($one['notice'] ?? '')) === true,
        'a one-table restore says the same in its notice', brs_say($one));
    brs_check($stamps() === $held, 'and empties the same stamps', brs_say($stamps()));

    // A database that has not had migration 524.
    $w->query('ALTER TABLE `tblAnnouncements` DROP COLUMN `emailLiveAt`');
    try {
        $older = $backup->snapshot('proof 35, before 524');
        if (brs_check($older['success'] === true, 'a snapshot of a database without the column is taken', brs_say($older)) === true) {
            foreach (['rehearsal' => true, 'restore' => false] as $name => $dry) {
                $answer = $backup->restoreAll((string) $older['directory'], $dry);
                brs_check(($answer['success'] ?? false) === true && str_contains(implode(' ', (array) ($answer['warnings'] ?? [])), 'announcement') === false,
                    'without the column, a whole ' . $name . ' still works and says nothing about announcements', brs_say($answer));
            }
            $answer = $backup->restoreTable((string) $older['directory'], 'tblAnnouncements');
            brs_check(($answer['success'] ?? false) === true && str_contains((string) ($answer['notice'] ?? ''), 'announcement') === false,
                'and so does a one-table restore', brs_say($answer));
        }
    } finally {
        brs_runMigration('524_announcement_email.sql');
    }
    $w->query('DELETE FROM `tblAnnouncements` WHERE `announcementID` >= 970000');
}

/**
 * PROOF 33 (#1226). Uploaded logos travel with a snapshot.
 *
 * A logo is a file; the database holds only its name. Before this, a restore
 * onto a fresh server brought back a name pointing at nothing.
 *
 * A. a snapshot copies each well-named logo as `logo_<name>` and lists it in
 *    the manifest's `files` with its size and SHA-256; a badly named file and
 *    a link are NOT copied;
 * B. a real restore puts a deleted logo back, byte for byte, and deletes
 *    nothing that is there;
 * C. a rehearsal writes no file;
 * D. a logo file damaged inside the snapshot is refused BEFORE the database is
 *    touched;
 * E. a snapshot with no `files` (an older one) leaves the logo folder alone.
 *
 * WHAT IT CANNOT SHOW: a disk that fills part-way through putting the files back.
 */
function brs_proof33(): void
{
    $backup  = brs_backup('p33');
    brs_check(DbBackup::LOGO_NAME_PATTERN === \Portal\Core\OrganisationLogo::NAME_PATTERN, 'the backup\'s copy of the logo name pattern is the same as OrganisationLogo\'s');
    $folder  = Brs::$root . '/_uploads/brand';
    if (is_dir($folder) === false) {
        mkdir($folder, 0750, true);
    }
    $name    = str_repeat('ab', 16) . '.png';
    $other   = str_repeat('cd', 16) . '.svg';
    $bytes   = "\x89PNG-proof33-" . random_bytes(24);
    file_put_contents($folder . '/' . $name, $bytes);
    file_put_contents($folder . '/' . $other, '<svg xmlns="http://www.w3.org/2000/svg"/>');
    file_put_contents($folder . '/notes.txt', 'not a logo');
    $taken = $backup->snapshot('proof 33');
    if (brs_check($taken['success'] === true, 'a snapshot is taken with logos on disk', brs_say($taken)) === false) {
        return;
    }
    $dir      = (string) $taken['directory'];
    $manifest = json_decode((string) file_get_contents($dir . '/_manifest.json'), true);
    $files    = (array) ($manifest['files'] ?? []);
    brs_check(
        array_keys($files) === ['logo_' . $name, 'logo_' . $other]
        && is_file($dir . '/logo_' . $name) === true && is_file($dir . '/logo_notes.txt') === false
        && ($files['logo_' . $name]['sha256'] ?? '') === hash('sha256', $bytes) && ($files['logo_' . $name]['bytes'] ?? -1) === strlen($bytes),
        'A. both logos are copied and listed with size and fingerprint; the stray text file is not',
        brs_say($files)
    );

    unlink($folder . '/' . $name);
    file_put_contents($folder . '/' . str_repeat('ef', 16) . '.png', 'newer logo');
    $rehearsal = $backup->restoreAll($dir, true);
    brs_check($rehearsal['success'] === true && is_file($folder . '/' . $name) === false, 'C. a rehearsal writes no logo file', brs_say($rehearsal));

    // D: damage the copy inside the snapshot.
    $good = (string) file_get_contents($dir . '/logo_' . $name);
    file_put_contents($dir . '/logo_' . $name, $good . 'x');
    $refused = $backup->restoreAll($dir, false);
    brs_check(
        $refused['success'] === false && str_contains((string) $refused['error'], 'logo') === true && str_contains((string) $refused['error'], 'Nothing has been changed') === true && is_file($folder . '/' . $name) === false,
        'D. a damaged logo inside the snapshot is refused before anything changes',
        brs_say($refused)
    );
    file_put_contents($dir . '/logo_' . $name, $good);

    $back = $backup->restoreAll($dir, false);
    brs_check(
        $back['success'] === true && (string) @file_get_contents($folder . '/' . $name) === $bytes
        && is_file($folder . '/' . str_repeat('ef', 16) . '.png') === true && glob($folder . '/*.part') === [],
        'B. the deleted logo is back byte for byte, the newer one is still there, no temporary file is left',
        brs_say($back)
    );

    // E: an older snapshot (no files) must not touch the folder.
    unset($manifest['files']);
    file_put_contents($dir . '/_manifest.json', json_encode($manifest));
    unlink($folder . '/' . $name);
    $old = $backup->restoreAll($dir, false);
    brs_check($old['success'] === true && is_file($folder . '/' . $name) === false, 'E. a snapshot with no logo list leaves the logo folder alone', brs_say($old));

    foreach (glob($folder . '/*') ?: [] as $one) {
        unlink($one);
    }
}

$proofs = [
    1  => ['Imported calendar events with awkward raw bytes (#577)', 'brs_proof1', false],
    2  => ['Rows that point at rows of their own table (#578)', 'brs_proof2', false],
    3  => ['"Last changed" dates are not re-stamped when a pointer is filled in', 'brs_proof3', false],
    4  => ['The check-only run is a rehearsal: the restore\'s own answer, and nothing changed', 'brs_proof4', false],
    6  => ['A snapshot in the old form still restores', 'brs_proof6', false],
    8  => ['A table file cut short is refused before anything is touched', 'brs_proof8', false],
    10 => ['Moments survive a change of time zone, and the night the clocks go back', 'brs_proof10', false],
    12 => ['prune() keeps finished snapshots and leaves alone what it should', 'brs_proof12', false],
    13 => ['Rows linked to their own table by the strict kind of link', 'brs_proof13', false],
    14 => ['An unknown column type is refused; every known type comes back identical', 'brs_proof14', false],
    16 => ['A link added after the snapshot was taken: a pointer at a row that is gone', 'brs_proof16', false],
    17 => ['Putting one table back', 'brs_proof17', false],
    18 => ['A restore never says yes while the database says it changed a value, whatever the host\'s own settings', 'brs_proof18', false],
    19 => ['Names and folders: outside the backups folder, odd names, Delete, marked bytes, a name already taken', 'brs_proof19', false],
    20 => ['A large row the database accepts by itself goes back; one larger than the database\'s limit is refused in words', 'brs_proof20', false],
    21 => ['A table the database cannot undo changes to is refused before anything is touched', 'brs_proof21', false],
    22 => ['Tables that are not in the snapshot: what putting it back does to them is counted and said', 'brs_proof22', false],
    23 => ['An undo the database does not confirm closes the connection, and the result says so', 'brs_proof23', false],
    24 => ['A value not on its column\'s list of choices: the snapshot says at once that it cannot be put back whole', 'brs_proof24', false],
    25 => ['A snapshot taken before migration 217 goes back onto a database that has run it (#604)', 'brs_proof25', false],
    26 => ['The tables a one-table restore refuses by name, and a whole restore still puts back', 'brs_proof26', false],
    27 => ['Rows a restore cannot put back are kept, not lost (#694)', 'brs_proof27', false],
    28 => ['Rows waiting to be put back survive a restore (#697)', 'brs_proof28', false],
    29 => ['A snapshot says whether it was read at one moment in time, and whether anything is calling the scheduled job (#581)', 'brs_proof29', false],
    30 => ['This month\'s translation counters are not put back by a restore (#801)', 'brs_proof30', false],
    31 => ['A snapshot taken before migration 290 puts no remembered map answer back (#1037, D-183)', 'brs_proof31', false],
    32 => ['A whole restore moves every account\'s sign-in number, so every session ends (#1137)', 'brs_proof32', false],
    33 => ['Uploaded logos travel with a snapshot and are checked before a restore (#1226)', 'brs_proof33', false],
    35 => ['A restore never e-mails an announcement by itself (#1224)', 'brs_proof35', false],
    // These four need the large table, so they run together at the end.
    5  => ['A large table under a fixed memory limit (#579)', 'brs_proof5', true],
    7  => ['A snapshot that fails or is killed is never counted as a backup', 'brs_proof7', true],
    9  => ['A restore that fails or is killed half way changes nothing (#472)', 'brs_proof9', true],
    11 => ['A record saved while a snapshot runs is in it whole or not at all', 'brs_proof11', true],
    // LAST ON PURPOSE: it defines PORTAL_VERSION, which no other proof has.
    34 => ['A restore of an older database is not upgraded again by itself (D-303)', 'brs_proof34', false],
];
$only = isset($options['only']) === true ? array_map('intval', explode(',', (string) $options['only'])) : array_keys($proofs);

echo "Backup and restore self-test\n";
echo str_repeat('=', 78) . "\n";
printf(
    "Database %s on %s:%s, server %s, as user %s. PHP %s.\n",
    brs_env('SELFTEST_DB_NAME', ''),
    brs_env('SELFTEST_DB_HOST', '127.0.0.1'),
    brs_env('SELFTEST_DB_PORT', '3306'),
    Brs::$writer->server_info,
    brs_env('SELFTEST_DB_USER', 'root'),
    PHP_VERSION
);

// The starting state. Anything left over from a run that was cut short is
// cleared away first, with the same tidy-up every proof begins with.
brs_tidy();
Brs::$sessionLinkAtStart = brs_sessionLink();
Brs::$base = brs_fingerprint();
// 🩹 The rows of the tables a restore may hold back, kept so brs_reset() can put
//    any that a CASCADE removed back before it compares. See
//    brs_putHeldBackRows() for the mechanism and why this is not papering over
//    it. Captured here, from the pristine database, so it can never pick up a
//    change some proof made.
Brs::$heldBackBase = brs_savedHeldBack();
$rowsAtStart = 0;
foreach (Brs::$base as $line) {
    $rowsAtStart += (int) $line;
}
printf("Starting state: %d tables, %d rows. Every comparison below is of every value in all of them.\n", count(Brs::$base), $rowsAtStart);
if (count(Brs::$base) < 200) {
    echo "REFUSED. This database has fewer than 200 tables, so it was not built from web/_sql/full_schema.sql.\n";
    echo "Nothing was run, and nothing is proved.\n";
    exit(2);
}

if (isset($options['write-samples']) === true) {
    brs_addByteRows();
    $taken = brs_backup('samples')->snapshot('sample for the schema check');
    if ($taken['success'] !== true) {
        echo 'Could not take the snapshot to make samples from: ' . brs_say($taken) . "\n";
        exit(1);
    }
    brs_writeSamples($taken['directory']);
    brs_reset(false);
    brs_removeFolder(Brs::$root);
    echo 'Sample files written to ' . BRS_SAMPLE_DIR . "\n";
    exit(0);
}

$passed = [];
$failed = [];
foreach ($proofs as $number => [$title, $function, $needsBigRows]) {
    if (in_array($number, $only, true) === false) {
        continue;
    }
    echo "\nProof " . $number . '. ' . $title . "\n";
    brs_reset($needsBigRows);
    Brs::$proofOk = true;
    $checksBefore = Brs::$checks;
    try {
        $function();
    } catch (Throwable $e) {
        // A proof that stops with an error has failed; say where, and carry on
        // with the others.
        brs_check(false, 'the proof ran to its end', get_class($e) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ')');
    }
    if (Brs::$checks === $checksBefore) {
        brs_check(false, 'the proof made at least one check');
    }
    if (Brs::$proofOk === true) {
        $passed[] = $number;
    } else {
        $failed[] = $number;
    }
}

// Leave the database as it was found, and say so.
brs_reset(false);
brs_removeFolder(Brs::$root);

sort($passed);
sort($failed);
echo "\n" . str_repeat('=', 78) . "\n";
printf("%d proof(s) run, %d check(s) made. Passed: %s. Failed: %s.\n", count($passed) + count($failed), Brs::$checks, $passed === [] ? 'none' : implode(', ', $passed), $failed === [] ? 'none' : implode(', ', $failed));
if (count($passed) + count($failed) < count($proofs)) {
    echo "Only some proofs were selected (--only), so this run does not prove the whole set.\n";
}
echo "The database was put back to its starting state and checked.\n";
if ($failed !== []) {
    echo "\nThe portal's backup or restore is broken. Do not release this.\n";
}
echo "REACHED THE END\n";
exit($failed === [] ? 0 : 1);
