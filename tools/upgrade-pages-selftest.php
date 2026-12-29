<?php
// Path: tools/upgrade-pages-selftest.php
/**
 * -----------------------------------------------------------------------------
 * When an upgrade closes the portal, on the REAL pages — self-test 🚧🔢 (#499)
 * -----------------------------------------------------------------------------
 * THE RULES THIS HOLDS (Portal\Core\Maintenance, 13 October 2026)
 *   1. The portal is closed for an upgrade only while a database upgrade is
 *      actually waiting. (It used to be "closed whenever the recorded version
 *      is behind the files'", and a newer package with no database upgrade
 *      in it left every member on the holding page for ever.)
 *   2. THE PORTAL NEVER RECORDS THE VERSION BY ITSELF. Only the Upgrade
 *      page's button does. (For a few hours it recorded the version on the
 *      first request that found nothing waiting. A request that arrived
 *      while a newer version was half uploaded then recorded it, and the
 *      upgrade file that landed a moment later never closed the portal.)
 *   3. While the version is behind, or the newest file under _sql is not the
 *      one recorded in `portal.schema_newest` (#1189), every request asks
 *      whether an upgrade is waiting, once. While the versions are equal AND
 *      the recorded file is the newest, nothing is asked at all.
 *   4. A global administrator who lands on "/" or the dashboard while an
 *      upgrade closes the portal is sent to the Upgrade page (#1190).
 * Nothing tested any of them before this file.
 *
 * WHAT IT DOES
 * It copies `web/` into a NEW scratch folder, gives the copy a throwaway
 * connection file, starts two of PHP's built-in web servers on it, signs a
 * made-up global administrator and a made-up member in through the real
 * sign-in page, and sends real requests. It checks:
 *
 *   A. Versions equal (the ordinary day): the portal answers, and the gate
 *      asks the database nothing about upgrades.
 *   B. Files newer, NOTHING waiting: ten requests, by a stranger, a member
 *      and the health address, on both servers. Open every time; the version
 *      is still not recorded; each request asked exactly once. The health
 *      page and the Upgrade page tell an administrator what to do, and
 *      opening them records nothing either. Admin, Migrations is a signpost.
 *   C. THEN THE UPGRADE FILE ARRIVES (the half-uploaded version, completed):
 *      closed at once for a stranger and a member; nothing recorded; the
 *      Upgrade page offers its button; Admin, Migrations runs nothing, by
 *      GET or by POST; the button runs the upgrade and records the version
 *      ONCE; the portal is open again, and nothing is asked any more.
 *   D. Files newer, nothing waiting, the button "Finish the upgrade": it
 *      takes NO snapshot, puts a missing "refuse everything" file back,
 *      checks the stored secrets and records the version once. The same with
 *      the portal closed by its own switch: the button opens it.
 *   E. The portal cannot tell (the `_sql` folder unreadable; the table of
 *      applied upgrades missing): closed; nothing recorded; the Upgrade page
 *      and the health page say why; a form sent with nothing listed runs
 *      nothing. With both back, the portal is open and STILL records nothing.
 *
 * ADDED AFTER THE SECOND CHECK OF THE GATE (13 October 2026), which planted
 * ten faults of its own and found that six of them left this file passing:
 *
 *   F. A database upgrade that FAILS half way: nothing recorded, still
 *      closed, the reason shown, the button offered again and safe to press
 *      again, the words "Applying database migrations" taken away; then the
 *      file mended and the upgrade finished.
 *   G. A `_sql` folder that holds no numbered file at all: closed, and the
 *      page says so (an unfinished upload must not read as "nothing waiting").
 *   H. A name the database has recorded that no file has, beside a file that
 *      IS waiting: closed. "Is anything waiting" goes by names, not by counts.
 *   I. A recorded version AHEAD of the files', and one never recorded: open,
 *      nothing asked, no button.
 *   J. The table of applied upgrades THERE but unreadable: the Upgrade page
 *      is drawn (it was "Server Error"), says why, gives the advice for THAT
 *      cause, and offers no button. A table that is missing gets its own
 *      advice. Each cause has its own.
 *   K. An upgrade file that records itself and then fails: the "Finish the
 *      upgrade" card does not print a sentence kept from before the run.
 *   L. Admin, Migrations and an administrator of ONE organisation: refused
 *      in words and written down, with the versions equal and a file
 *      waiting; a member too; a global administrator still gets the page.
 *   M. One organisation's own row for the recorded version does not count,
 *      and the Settings page refuses to change, add or delete the setting.
 *
 * ADDED FOR THE UPGRADE FROM AN OLDER TEST COPY (15 December 2026, #1189 and
 * #1190), where the version number was the same on both sides:
 *
 *   U1. Versions equal, no recorded newest file, one upgrade waiting: closed;
 *       the button runs it and records the version AND the newest file.
 *   U6. In that same state, a global administrator signs in and ends on the
 *       Upgrade page; "/" and the dashboard send them there.
 *   U7. In that same state, an administrator of ONE organisation is held back.
 *   U8. Closed by the portal's own switch with nothing waiting: nobody is sent
 *       to the Upgrade page.
 *   U2. Versions equal and the newest file recorded: open even with the table
 *       of applied upgrades renamed away, so the database is not asked.
 *   U3. Then a newer file lands: closed at once.
 *   U4. A stale record with nothing waiting: open, the notice says so, and
 *       "Finish the upgrade" records the newest file.
 *   U5. The Settings page refuses to add, change or delete that record, and
 *       one organisation's own row of it does not count.
 *
 * ADDED FOR A DATABASE AHEAD OF THE FILES (16 December 2026, #1192), an older
 * package put back over a newer database:
 *
 *   A1. A newer recorded version: the Upgrade page says so, offers neither
 *       button, refuses a form sent anyway, and nothing is recorded or
 *       snapshotted.
 *   A2. The same version and a recorded newest file with a higher number:
 *       the same, and the portal stays open.
 *   A3. A2 with a file the database has not recorded: it is not run, by the
 *       Upgrade page or by Admin, Migrations.
 *   A4. NOT ahead: a recorded name no file has; and a LOWER recorded number,
 *       which is stale and is recorded by the button as before.
 *   A6. The newer record lands after the request began: recordVersion()
 *       reads again and writes nothing (a trigger makes that moment).
 *   A5. SchemaAhead::isAhead() itself, as a table of cases.
 *
 * HOW "ASKS NOTHING", "ASKS ONCE" AND "RECORDED ONCE" ARE COUNTED. The
 * database server's own log of every statement is switched on (into a table)
 * for the run, and the test counts how often the gate's question and the
 * recording statement were run. That needs a database user allowed to change
 * the server's settings (root on a throwaway server). The log is switched
 * back at the end.
 *
 * SAFETY
 * - It refuses unless the database's name starts with `selftest_`. Its two
 *   accounts (919001 to 919003), the settings it changes, its activity lines
 *   and error rows are removed or put back at the start and at the end, and
 *   so is everything sections F to M make (rows, a renamed column, files).
 * - Do NOT run it at the same moment as another self-test on the same
 *   database SERVER: it counts statements server-wide.
 * - The scratch folder is a NEW child of `SELFTEST_WEB_DIR` (or the system's
 *   temporary folder), deleted at the end only if it still holds this run's
 *   marker. `web/_auth_keys` is never read or copied.
 * - Each server is started with its command as a list (no shell) and is one
 *   process, stopped by its own number. Every answer must carry this run's
 *   header.
 *
 * WHAT THIS CANNOT PROVE
 * - Apache: the router only imitates `.htaccess`.
 * - What the question costs in time. It counts that it is asked once a
 *   request; the time (about half a millisecond) was measured by hand.
 * - Two presses of the Upgrade page's button at the same moment, or a
 *   second apart.
 * - An upgrade that really changes the database: the waiting files here do
 *   nothing, or write one made-up setting and then fail on purpose.
 *   tools/e2e-migrations/ runs the real ones.
 * - Every way a table can be unreadable. Section J renames its column. A
 *   database user whose right to read the table was taken away gets the
 *   same answer from Migrator::waiting() by a different error; that was
 *   tried once by hand on 13 October 2026, on the question alone and not
 *   through the pages, and is not repeated here.
 * - An upgrade file that is waiting but sorts BELOW the recorded newest file.
 *   With the versions equal that does not close the portal; section L uses
 *   that state.
 * - MariaDB.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… SELFTEST_DB_USER=root \
 *         SELFTEST_DB_PASS=… SELFTEST_WEB_PORT=9850 [SELFTEST_WEB_PORT_2=9851] \
 *         php tools/upgrade-pages-selftest.php
 * Exit:   0 only if every check passed and the run reached its end (it prints
 *         "REACHED THE END" last); 1 if a check failed; 2 if it could not run.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.4.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/499
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

// Loaded for its plain helpers (brs_env, brs_connect, brs_check, brs_waitFor,
// brs_removeFolder). It returns before its own run when it is not the script
// being run.
require __DIR__ . '/backup-restore-selftest.php';

const UPS_ROOT      = 919001;   // a global administrator
const UPS_MEMBER    = 919002;
const UPS_ADMIN     = 919003;   // an administrator of ONE organisation, not a global one
const UPS_ERASED    = 919004;   // #1138 item 7: an account emptied by an erasure, belonging to no organisation
const UPS_ORPHAN    = 919005;   // #1138 item 7: an ordinary member with no organisation
const UPS_MIGRATION = '998_upgrade_pages_selftest.sql';
/** Files sections F to M put under _sql for a moment, and names they record. Each does nothing, or fails on purpose. */
const UPS_FAILS     = '997_upgrade_pages_selftest_fails.sql';
const UPS_PHANTOM   = '996_upgrade_pages_selftest_recorded_but_no_file.sql';
const UPS_WAITS     = '995_upgrade_pages_selftest_waits.sql';
const UPS_SELF      = '994_upgrade_pages_selftest_records_itself.sql';
const UPS_EQUAL     = '993_upgrade_pages_selftest_versions_equal.sql';
/** Section V: the upgrade the portal finishes by itself (#1248). */
const UPS_AUTO      = '992_upgrade_pages_selftest_by_itself.sql';
const UPS_AUTO2     = '991_upgrade_pages_selftest_by_itself_fails.sql';
/** A database change that is in _sql and not on the package's list (#1282). */
const UPS_UNLISTED  = '990_upgrade_pages_selftest_not_listed.sql';
/** Section U3: a file newer than every other. */
const UPS_NEWEST    = '999_selftest.sql';
/** A table that does not exist: asking for it is how a file is made to fail. */
const UPS_NO_TABLE  = 'tblZzUpsNoSuchTable';
/** A setting the failing file's FIRST statement writes, to show the half that ran. */
const UPS_HALF      = 'selftest.upgradePages.firstStatementRan';
/** An ordinary setting, added, changed and deleted on the Settings page as a control. */
const UPS_CONTROL   = 'selftest.upgradePages.ordinarySetting';
const UPS_OLD       = '0.0.1';  // a version older than any the portal has had
/** A page a stranger is sent on to the sign-in page from (302) when the portal is open, and held back from (503) when it is closed. */
const UPS_PAGE      = '/dashboard';
/** The gate's two statements, as the server's log shows them being run. */
const UPS_ASKS    = 'SELECT `filename` FROM `tblMigrations`%';
const UPS_RECORDS = 'INSERT INTO `tblSettings`%portal.installed_version%';

$ups = ['procs' => [], 'child' => '', 'token' => bin2hex(random_bytes(16)), 'ports' => [], 'logMark' => 0, 'errMark' => null,
    'put_back' => [], 'log_was' => null, 'cleaned' => false, 'mark' => false];

function ups_refuse(string $why): never
{
    echo 'REFUSED. ' . $why . "\nNothing was run, and nothing is proved.\n";
    exit(2);
}

/** Remove this test's own rows and put back what it changed. Safe to run twice. */
function ups_tidyDatabase(): void
{
    global $ups;
    $w = Brs::$writer;
    $w->query('SET SESSION foreign_key_checks = 0');
    foreach (['tblLocalAccounts', 'tblUserSites', 'tblUsers', 'tblActivityLogs'] as $table) {
        $w->query('DELETE FROM `' . $table . '` WHERE userID BETWEEN ' . UPS_ROOT . ' AND ' . UPS_ORPHAN);
    }
    if ($ups['logMark'] > 0) {
        $w->query("DELETE FROM tblActivityLogs WHERE logID > " . (int) $ups['logMark'] . " AND activityType IN ('PortalVersionRecorded', 'SecretSettingsRepaired', 'UpgradeSnapshotWithoutLogos')");
    }
    if ($ups['errMark'] !== null) {
        $w->query('DELETE FROM tblErrors WHERE errorID > ' . (int) $ups['errMark']);
    }
    $w->query('SET SESSION foreign_key_checks = 1');
    // Section E sets the table of applied upgrades aside. If the run died
    // there, put the real one back (the Upgrade page makes an empty one).
    if ((int) $w->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'tblZzUpsSetAside'")->fetch_row()[0] === 1) {
        $w->query('DROP TABLE IF EXISTS tblMigrations');
        $w->query('RENAME TABLE tblZzUpsSetAside TO tblMigrations');
    }
    // Section J renames the table's one column for a moment.
    if ((int) $w->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'tblMigrations' AND column_name = 'filenameSetAside'")->fetch_row()[0] === 1) {
        $w->query('ALTER TABLE tblMigrations RENAME COLUMN filenameSetAside TO filename');
    }
    $w->query("DELETE FROM tblMigrations WHERE filename IN ('" . implode("', '", [UPS_MIGRATION, UPS_FAILS, UPS_PHANTOM, UPS_WAITS, UPS_SELF, UPS_EQUAL, UPS_AUTO, UPS_AUTO2, UPS_UNLISTED, UPS_NEWEST]) . "')");
    // Section V makes a table with a value no restore would accept.
    $w->query('DROP TABLE IF EXISTS tblZzUpsUnlisted');
    // Section V: what the portal remembers about upgrading itself, and the switch.
    $w->query("DELETE FROM tblSettings WHERE settingKey = 'portal.upgrade.auto_state'");
    $w->query("UPDATE tblSettings SET settingValue = '1' WHERE settingKey = 'portal.upgrade.automatic' AND siteID IS NULL");
    // The recorded newest upgrade file (#1189): put back as it was found, or
    // taken away if the database had none.
    if ($ups['mark'] !== false) {
        ups_setMark($ups['mark']);
    }
    $w->query("DELETE FROM tblSettings WHERE settingKey IN ('" . UPS_HALF . "', '" . UPS_CONTROL . "')");
    // Section M makes one organisation's own row for the recorded version.
    $w->query("DELETE FROM tblSettings WHERE settingKey = 'portal.installed_version' AND siteID IS NOT NULL");
    foreach ($ups['put_back'] as $key => $value) {
        $w->prepare('UPDATE tblSettings SET settingValue = ? WHERE settingKey = ? AND siteID IS NULL')->execute([$value, $key]);
        // Section M asks the Settings page to delete the recorded version. If
        // a faulty page did, put the row back: the next run needs it.
        if ((int) $w->query("SELECT COUNT(*) FROM tblSettings WHERE settingKey = '" . $key . "' AND siteID IS NULL")->fetch_row()[0] === 0) {
            $w->prepare('INSERT INTO tblSettings (siteID, settingKey, settingValue) VALUES (NULL, ?, ?)')->execute([$key, $value]);
        }
    }
}

/** Stop the servers, put the server's log setting back, delete the scratch folder, tidy the database. Also runs if the script dies. */
function ups_cleanup(): void
{
    global $ups;
    if ($ups['cleaned'] === true) {
        return;
    }
    $ups['cleaned'] = true;
    foreach ($ups['procs'] as $proc) {
        if (is_resource($proc) === true) {
            proc_terminate($proc);   // by its own process number
            proc_close($proc);
        }
    }
    try {
        if ($ups['log_was'] !== null) {
            Brs::$writer->query("SET GLOBAL general_log = '" . ($ups['log_was'][0] === '1' ? 'ON' : 'OFF') . "'");
            Brs::$writer->query("SET GLOBAL log_output = '" . Brs::$writer->real_escape_string($ups['log_was'][1]) . "'");
        }
        ups_tidyDatabase();
    } catch (Throwable $e) {
        echo 'The database could not be tidied: ' . $e->getMessage() . "\n";
    }
    if ($ups['child'] !== '' && @file_get_contents($ups['child'] . '/.upgrade-pages-selftest-owner') === $ups['token']) {
        @chmod($ups['child'] . '/web/_sql', 0700);   // section E takes this away for a moment
        brs_removeFolder($ups['child']);
    }
}

function ups_portAnswers(int $port): bool
{
    $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.5);
    if (is_resource($socket) === true) {
        fclose($socket);
        return true;
    }
    return false;
}

/** A request, not yet sent. $jar says who is asking ('' for a stranger); $server is 0 or 1. */
function ups_handle(string $jar, string $method, string $path, ?array $post = null, int $server = 0): CurlHandle
{
    global $ups;
    $handle = curl_init('http://127.0.0.1:' . $ups['ports'][$server] . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 600,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_HTTPHEADER => ['Expect:'],
    ]);
    if ($jar !== '') {
        curl_setopt_array($handle, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    }
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post ?? []));
    }
    return $handle;
}

/** Read what a sent request was answered with. */
function ups_answer(CurlHandle $handle, string|false $raw): array
{
    global $ups;
    if ($raw === false || $raw === '') {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle)];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $head     = substr($raw, 0, $headSize);
    if (preg_match('/^X-Upgrade-Pages-Selftest:\s*' . $ups['token'] . '\s*$/mi', $head) !== 1) {
        return ['status' => -1, 'location' => '', 'body' => 'an answer without this run\'s header: it came from a server this run did not start'];
    }
    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S+)\s*$/mi', $head, $found) === 1 ? $found[1] : '',
        'body'     => substr($raw, $headSize),
    ];
}

function ups_request(string $jar, string $method, string $path, ?array $post = null): array
{
    $handle = ups_handle($jar, $method, $path, $post);
    return ups_answer($handle, curl_exec($handle));
}

function ups_token(string $html): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $found) === 1 ? $found[1] : '';
}

function ups_text(string $html): string
{
    return (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
}

/** Is this answer the holding page? */
function ups_isHoldingPage(array $answer): bool
{
    return $answer['status'] === 503 && str_contains($answer['body'], '<h1>Portal Maintenance</h1>') === true;
}

/** The Upgrade page's "could not tell" box: its cause, its words, and its advice. */
function ups_cannotTellBox(string $html): array
{
    if (preg_match('/<div class="alert alert-warning" id="upgrade-cannot-tell" data-cause="([a-z-]*)">(.*?)<\/div>/s', $html, $found) !== 1) {
        return ['cause' => '(no such box)', 'words' => '', 'advice' => ''];
    }
    return [
        'cause'  => $found[1],
        'words'  => ups_text($found[2]),
        'advice' => preg_match('/<span id="upgrade-advice">(.*?)<\/span>/s', $found[2], $advice) === 1 ? ups_text($advice[1]) : '',
    ];
}

/** Does the Upgrade page offer anything to press? (Either button, or the "go on anyway" one.) */
function ups_offersAButton(string $html): bool
{
    return str_contains($html, 'id="upgrade-finish"') === true || str_contains($html, 'Pending Migration') === true
        || str_contains($html, 'go_on_without_way_back') === true;
}

/** How many activity-log lines of one kind were written since the mark: for one account, or (0) for anybody. */
function ups_lines(string $type, int $userId = 0): int
{
    global $ups;
    $statement = Brs::$writer->prepare('SELECT COUNT(*) FROM tblActivityLogs WHERE logID > ? AND activityType = ? AND (? = 0 OR userID = ?)');
    $statement->execute([(int) $ups['logMark'], $type, $userId, $userId]);
    return (int) $statement->get_result()->fetch_row()[0];
}

/** One portal-wide setting, read straight from the database. */
function ups_setting(string $key): string
{
    $statement = Brs::$writer->prepare('SELECT settingValue FROM tblSettings WHERE settingKey = ? AND siteID IS NULL');
    $statement->execute([$key]);
    return (string) ($statement->get_result()->fetch_row()[0] ?? '');
}

function ups_set(string $key, string $value): void
{
    Brs::$writer->prepare('UPDATE tblSettings SET settingValue = ? WHERE settingKey = ? AND siteID IS NULL')->execute([$value, $key]);
}

/** Set the installation's recorded newest upgrade file (#1189); null takes the row away. */
function ups_setMark(?string $value): void
{
    Brs::$writer->query("DELETE FROM tblSettings WHERE settingKey = 'portal.schema_newest'");
    if ($value !== null) {
        Brs::$writer->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'portal.schema_newest', ?, '', 0)")->execute([$value]);
    }
}

/** The newest numbered file in a folder, worked out here and not by asking the portal. */
function ups_newestIn(string $folder): string
{
    $names = array_map('basename', glob($folder . '/[0-9][0-9][0-9]_*.sql') ?: []);
    sort($names, SORT_STRING);
    return (string) end($names);
}

/**
 * How often the question "is an upgrade waiting?" has been asked, and the
 * recording statement run, by the server's own log. A statement sent as it
 * is appears there as "Query"; a prepared one as "Execute". Both are counted,
 * so that the count does not depend on which way the portal sends it.
 */
function ups_counts(): array
{
    $count = static fn (string $like): int => (int) Brs::$writer->query(
        "SELECT COUNT(*) FROM mysql.general_log WHERE command_type IN ('Query', 'Execute') AND CONVERT(argument USING utf8mb4) LIKE '" . $like . "'"
    )->fetch_row()[0];
    return ['asks' => $count(UPS_ASKS), 'records' => $count(UPS_RECORDS)];
}

/** The health page's "Migrations" line, as words. */
function ups_healthLine(string $jar): string
{
    $page = ups_request($jar, 'GET', '/admin/maintenance/health');
    return preg_match('/Migrations.{0,400}?DB [^<]{0,900}/s', ups_text($page['body']), $found) === 1 ? $found[0] : '(no such line; HTTP ' . $page['status'] . ')';
}

/** The activity-log lines that say the version was recorded, written since the mark. */
function ups_recordedLines(): array
{
    global $ups;
    return array_column(Brs::$writer->query(
        "SELECT activityDescription FROM tblActivityLogs WHERE logID > " . (int) $ups['logMark'] . " AND activityType = 'PortalVersionRecorded' ORDER BY logID"
    )->fetch_all(), 0);
}

/** A request, by somebody, on one of the two servers. */
function ups_on(int $server, string $jar, string $path): array
{
    $handle = ups_handle($jar, 'GET', $path, null, $server);
    return ups_answer($handle, curl_exec($handle));
}

/** Start again from "recorded version behind the files'", with no line in the log yet. */
function ups_setBehind(): void
{
    global $ups;
    ups_set('portal.installed_version', UPS_OLD);
    Brs::$writer->query("DELETE FROM tblActivityLogs WHERE logID > " . (int) $ups['logMark'] . " AND activityType = 'PortalVersionRecorded'");
}

// =============================================================================
// 🚦 Setting up
// =============================================================================

if (str_starts_with(brs_env('SELFTEST_DB_NAME', ''), 'selftest_') === false) {
    ups_refuse("Set SELFTEST_DB_NAME to a throwaway database whose name starts with selftest_ (got '" . brs_env('SELFTEST_DB_NAME', '') . "').");
}
$ups['ports'] = [(int) brs_env('SELFTEST_WEB_PORT', '0')];
$ups['ports'][] = (int) brs_env('SELFTEST_WEB_PORT_2', (string) ($ups['ports'][0] + 1));
foreach ($ups['ports'] as $port) {
    if ($port < 1024) {
        ups_refuse('Set SELFTEST_WEB_PORT to a free port for the test web server (the one after it is used too, or SELFTEST_WEB_PORT_2).');
    }
    if (ups_portAnswers($port) === true) {
        ups_refuse('Something already answers on port ' . $port . '.');
    }
}
if (function_exists('curl_init') === false) {
    ups_refuse('PHP\'s curl extension is needed to send the requests.');
}
try {
    Brs::$writer = brs_connect();
} catch (Throwable $e) {
    ups_refuse('Could not connect to the test database: ' . $e->getMessage());
}

$webSource = (string) realpath(__DIR__ . '/../web');
$parent    = (string) realpath(brs_env('SELFTEST_WEB_DIR', sys_get_temp_dir()));
if ($parent === '' || str_starts_with($parent . '/', dirname($webSource) . '/') === true || str_starts_with($webSource . '/', $parent . '/') === true) {
    ups_refuse('The scratch folder must be outside the repository.');
}
$filesVersion = (string) (require $webSource . '/_core/version.php');
if (version_compare(UPS_OLD, $filesVersion, '<') === false) {
    ups_refuse("The files' version ({$filesVersion}) is not newer than the old version this test records (" . UPS_OLD . ').');
}

register_shutdown_function('ups_cleanup');
foreach (['portal.installed_version', 'portal.maintenance.active', 'portal.maintenance.message'] as $key) {
    $row = Brs::$writer->query("SELECT settingValue FROM tblSettings WHERE settingKey = '" . $key . "' AND siteID IS NULL")->fetch_row();
    if ($row === null) {
        ups_refuse("The database has no portal-wide setting '{$key}'. Load web/_sql/full_schema.sql into it first.");
    }
    $ups['put_back'][$key] = (string) $row[0];
}
ups_tidyDatabase();
$markRow     = Brs::$writer->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'portal.schema_newest' AND siteID IS NULL")->fetch_row();
$ups['mark'] = $markRow === null ? null : (string) $markRow[0];
// The ordinary day, for sections A to M: the newest upgrade file is recorded.
ups_setMark(ups_newestIn($webSource . '/_sql'));
$ups['errMark'] = (int) Brs::$writer->query('SELECT COALESCE(MAX(errorID), 0) FROM tblErrors')->fetch_row()[0];
if ((int) Brs::$writer->query("SELECT COUNT(*) FROM tblMigrations")->fetch_row()[0] === 0) {
    ups_refuse('The database records no applied upgrade at all. Load web/_sql/full_schema.sql into it first.');
}

// 🧾 The server's own log of statements, into a table, for this run.
try {
    $ups['log_was'] = Brs::$writer->query('SELECT @@global.general_log, @@global.log_output')->fetch_row();
    Brs::$writer->query("SET GLOBAL log_output = 'TABLE'");
    Brs::$writer->query("SET GLOBAL general_log = 'ON'");
    Brs::$writer->query('SELECT COUNT(*) FROM mysql.general_log')->fetch_row();
} catch (Throwable $e) {
    ups_refuse('This test counts statements in the database server\'s own log, and could not switch that log on: ' . $e->getMessage()
        . ' Run it as a user allowed to change the server\'s settings (root, on a throwaway server).');
}

// 👥 Three accounts, signed in with a password made for this run: a global
//    administrator, a member, and an administrator of ONE organisation.
$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
$people   = [UPS_ROOT => ['root', 'Rae Root', 1, 0], UPS_MEMBER => ['member', 'Mel Member', 0, 0], UPS_ADMIN => ['admin', 'Ada Admin', 0, 1]];
foreach ($people as $id => [$who, $name, $isRoot, $isSiteAdmin]) {
    Brs::$writer->prepare('INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin) VALUES (?, ?, ?, 1, 0, ?)')
        ->execute([$id, $name, 'u' . $id . '.upgrade@selftest.invalid', $isRoot]);
    Brs::$writer->prepare('INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES (?, 1, 1, ?, 0)')->execute([$id, $isSiteAdmin]);
    Brs::$writer->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)')
        ->execute([$id, 'selftest-upgrade-' . $who, $hash]);
}

// 📁 The scratch copy of web/, with a throwaway connection file and key.
$child = $parent . '/upgrade-pages-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    ups_refuse("Could not make a NEW scratch folder '{$child}'.");
}
$ups['child'] = $child;
Brs::$root    = $child;   // the only folder brs_removeFolder() will touch
file_put_contents($child . '/.upgrade-pages-selftest-owner', $ups['token']);   // the marker FIRST
mkdir($child . '/web', 0700);
$copied = 0;
$tree   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webSource, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($tree as $path => $info) {
    $relative = substr((string) $path, strlen($webSource) + 1);
    if (in_array(explode('/', $relative)[0], ['_auth_keys', '_uploads', '_backups', '_libraries'], true) === true) {
        continue;
    }
    if ($info->isLink() === true) {
        ups_refuse('web/ holds a link (' . $relative . '); refusing to copy it.');
    }
    if ($info->isDir() === true) {
        mkdir($child . '/web/' . $relative, 0700);
    } else {
        copy((string) $path, $child . '/web/' . $relative);
        $copied++;
    }
}
if ($copied < 100) {
    ups_refuse("The copy of web/ holds only {$copied} files.");
}
mkdir($child . '/web/_auth_keys', 0700);
mkdir($child . '/web/_backups', 0750);
mkdir($child . '/sessions', 0700);
$backups = $child . '/web/_backups';
$sqlDir  = $child . '/web/_sql';
file_put_contents($child . '/web/_auth_keys/auth_creds.php', "<?php\n// Written by tools/upgrade-pages-selftest.php for one run; deleted with its folder.\nreturn " . var_export([
    'db_host' => brs_env('SELFTEST_DB_HOST', '127.0.0.1'), 'db_user' => brs_env('SELFTEST_DB_USER', 'root'),
    'db_pass' => brs_env('SELFTEST_DB_PASS', ''), 'db_name' => brs_env('SELFTEST_DB_NAME', ''), 'db_port' => (int) brs_env('SELFTEST_DB_PORT', '3306'),
], true) . ";\n");
file_put_contents($child . '/web/_auth_keys/enc.key', bin2hex(random_bytes(32)));

// The router: imitates web/public_html/.htaccess and marks every answer.
$router = <<<'ROUTER'
<?php
// Written by tools/upgrade-pages-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Upgrade-Pages-Selftest: __TOKEN__');
$root = (string) realpath(__DIR__ . '/web/public_html');
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (preg_match('#(^|/)\.(?!well-known)#', $uri) === 1) { http_response_code(403); exit('403'); }
if (preg_match('#\.(php\d?|phtml|phar)$#i', $uri) === 1 && in_array($uri, ['/index.php', '/api-docs/index.php', '/error.php'], true) === false) { http_response_code(404); exit('404'); }
// Required at the TOP LEVEL, never inside a function: the portal's start-up
// sets $mysqli and $SETTINGS as globals.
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
file_put_contents($child . '/router.php', str_replace('__TOKEN__', $ups['token'], $router));

// The two servers: each its command as a LIST (no shell in between) and ONE
// process, so nothing can outlive it.
$environment = getenv();
unset($environment['PHP_CLI_SERVER_WORKERS']);
$environment['PORTAL_ENV'] = 'prod';
foreach ($ups['ports'] as $number => $port) {
    $ups['procs'][$number] = proc_open(
        [PHP_BINARY, '-d', 'session.save_path=' . $child . '/sessions', '-d', 'error_log=' . $child . '/php-errors.log', '-d', 'log_errors=1',
            // No opcache: sections E and G take a folder away for a moment. A longer
            // time limit, because the machine this runs on may be busy.
            '-d', 'display_errors=0', '-d', 'opcache.enable=0', '-d', 'max_execution_time=300',
            '-S', '127.0.0.1:' . $port, '-t', $child . '/web/public_html', $child . '/router.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . '/server-output.log', 'a'], 2 => ['file', $child . '/server-output.log', 'a']],
        $pipes,
        $child,
        $environment
    );
    if (is_resource($ups['procs'][$number]) === false) {
        ups_refuse('The web server could not be started.');
    }
    brs_waitFor(static fn (): bool => ups_portAnswers($port), 15);
    if (ups_portAnswers($port) === false) {
        ups_refuse('The web server never answered on port ' . $port . '.');
    }
}

echo "When an upgrade closes the portal, on the real pages — self-test\n";
echo str_repeat('=', 78) . "\n";
printf(
    "Server processes %d and %d, ports %d and %d, PHP %s, database server %s, files' version %s.\n",
    (int) proc_get_status($ups['procs'][0])['pid'], (int) proc_get_status($ups['procs'][1])['pid'],
    $ups['ports'][0], $ups['ports'][1], PHP_VERSION, Brs::$writer->server_info, $filesVersion
);

// Signed in while the versions are equal, so that signing in is not what is measured.
ups_set('portal.installed_version', $filesVersion);
ups_set('portal.maintenance.active', '0');
$jar = [];
foreach ($people as [$who]) {
    $jar[$who] = $child . '/jar-' . $who . '.txt';
    $token     = ups_token(ups_request($jar[$who], 'GET', '/login')['body']);
    $in        = ups_request($jar[$who], 'POST', '/login', ['csrf_token' => $token, 'username' => 'selftest-upgrade-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 || str_contains($in['location'], 'login') === true) {
        ups_refuse("Signing in as selftest-upgrade-{$who} did not work (HTTP {$in['status']} {$in['location']}).");
    }
}
$ups['logMark'] = (int) Brs::$writer->query('SELECT COALESCE(MAX(logID), 0) FROM tblActivityLogs')->fetch_row()[0];

// =============================================================================
// 🧪 The checks
// =============================================================================

echo "\nA. Versions equal: the ordinary day\n";
$before   = ups_counts();
$stranger = ups_request('', 'GET', '/login');
$member   = ups_request($jar['member'], 'GET', '/dashboard');
$health   = ups_request('', 'GET', '/health');
$after    = ups_counts();
brs_check($stranger['status'] === 200 && $member['status'] === 200 && $health['status'] === 200, 'a stranger gets the sign-in page, a member the dashboard, and /health answers', "HTTP {$stranger['status']}, {$member['status']}, {$health['status']}");
brs_check($after === $before, 'and the gate asked the database nothing about upgrades and recorded nothing (three requests, no statement of either kind)', json_encode($before) . ' then ' . json_encode($after));
brs_check(Brs::$writer->query("SELECT COUNT(*) FROM mysql.general_log WHERE command_type = 'Execute'")->fetch_row()[0] > 0, 'CONTROL: the server\'s log does show the statements the portal runs');

echo "\nB. Files newer, nothing waiting: ten requests\n";
ups_setBehind();
$before = ups_counts();
// Ten requests: a stranger, a member and the health address, on both servers.
$ten = [
    [0, '', UPS_PAGE], [1, '', UPS_PAGE], [0, $jar['member'], '/dashboard'], [1, '', '/health'], [0, '', UPS_PAGE],
    [1, $jar['member'], '/dashboard'], [0, '', '/health'], [1, '', UPS_PAGE], [0, $jar['member'], '/dashboard'], [1, '', '/health'],
];
$notOpen = [];
foreach ($ten as $number => [$server, $who, $path]) {
    $answer = ups_on($server, $who, $path);
    $open   = $who === '' && $path === UPS_PAGE
        ? ($answer['status'] === 302 && str_contains($answer['location'], 'login') === true)
        : $answer['status'] === 200;
    if ($open === false || ups_isHoldingPage($answer) === true) {
        $notOpen[] = 'request ' . ($number + 1) . ' (' . ($who === '' ? 'a stranger' : 'a member') . ', ' . $path . '): HTTP ' . $answer['status'];
    }
}
$after = ups_counts();
brs_check($notOpen === [], 'OPEN EVERY TIME: a stranger is sent to sign in, a member gets the dashboard, /health answers; nobody gets the holding page', implode('; ', $notOpen));
brs_check(ups_setting('portal.installed_version') === UPS_OLD, 'THE VERSION IS STILL NOT RECORDED after ten requests', 'recorded: ' . ups_setting('portal.installed_version'));
brs_check($after['records'] === $before['records'] && ups_recordedLines() === [], 'the recording statement was never run, and no line in the activity log says a version was recorded', json_encode($before) . ' then ' . json_encode($after));
brs_check($after['asks'] - $before['asks'] === 10, 'each of the ten requests asked ONCE whether an upgrade is waiting: ten questions, not more', 'questions asked: ' . ($after['asks'] - $before['asks']));
$line = ups_healthLine($jar['root']);
brs_check(
    str_contains($line, 'DB ' . UPS_OLD . ' / code ' . $filesVersion) === true && str_contains($line, 'No database upgrade is waiting, so this does not close the portal.') === true
    && str_contains($line, 'every request asks the database whether an upgrade is waiting') === true
    && str_contains($line, 'Open the Upgrade page (/admin/upgrade) and press "Finish the upgrade".') === true,
    'the health page\'s Migrations line tells an administrator: nothing is waiting, every request is asking, and which button to press',
    $line
);
$page   = ups_request($jar['root'], 'GET', '/admin/upgrade');
$notice = preg_match('/<p id="upgrade-notice">(.*?)<\/p>/s', $page['body'], $found) === 1 ? ups_text($found[1]) : '';
brs_check(
    $page['status'] === 200 && str_contains($page['body'], 'id="upgrade-finish"') === true && preg_match('/<button type="submit" class="btn btn-warning">Finish the upgrade<\/button>/', $page['body']) === 1
    && str_contains($page['body'], 'None — schema is up to date') === true,
    'the Upgrade page says nothing is waiting AND offers "Finish the upgrade"',
    'HTTP ' . $page['status']
);
brs_check(
    str_contains($notice, 'newer than the version the database is recorded at (' . UPS_OLD . ')') === true
    && str_contains($notice, 'every request asks the database whether an upgrade is waiting') === true && str_contains($notice, 'Open the Upgrade page') === false,
    'and says the same sentence, without telling the reader to open the page they are on',
    $notice === '' ? 'no such sentence' : $notice
);
$signpost = ups_request($jar['root'], 'GET', '/admin/migrations');
brs_check(str_contains($signpost['body'], 'id="migrations-use-upgrade"') === true && str_contains($signpost['body'], 'name="run"') === false, 'Admin, Migrations points to the Upgrade page and offers nothing to run');
// The Admin dashboard. These lines were placed when the package was joined to
// the working branch (13 October 2026), after the package's own checks, so
// they are held here. WHY IT MATTERS: with nothing waiting the portal is open,
// and the dashboard is where an administrator would otherwise never learn that
// there is a button to press. An administrator of ONE organisation cannot open
// the Upgrade page or Migrations, so is shown neither the notice nor a link.
$dash      = ups_request($jar['root'], 'GET', '/admin');
$dashAdmin = ups_request($jar['admin'], 'GET', '/admin');
$dashNote  = preg_match('/<div class="alert alert-warning" role="alert" id="admin-upgrade-notice">(.*?)<\/div>/s', $dash['body'], $found) === 1 ? ups_text($found[1]) : '';
brs_check(
    $dash['status'] === 200 && str_contains($dashNote, 'No database upgrade is waiting, so this does not close the portal.') === true
    && str_contains($dashNote, 'Open the Upgrade page (/admin/upgrade) and press "Finish the upgrade".') === true
    && str_contains($dash['body'], 'Pending Migrations') === true && str_contains($dash['body'], 'admin/migrations') === true,
    'the Admin dashboard tells a GLOBAL administrator the same sentence, and shows them the way to Migrations',
    'HTTP ' . $dash['status'] . '; notice: ' . ($dashNote === '' ? 'none' : $dashNote)
);
brs_check(
    $dashAdmin['status'] === 200 && str_contains($dashAdmin['body'], 'Admin dashboard') === true
    && str_contains($dashAdmin['body'], 'id="admin-upgrade-notice"') === false
    && str_contains($dashAdmin['body'], 'Pending Migrations') === false && str_contains($dashAdmin['body'], 'admin/migrations') === false,
    'an administrator of ONE organisation gets the dashboard with no such notice and no link to Migrations (card, button or menu): both pages would refuse them',
    'HTTP ' . $dashAdmin['status'] . '; notice there: ' . (str_contains($dashAdmin['body'], 'id="admin-upgrade-notice"') === true ? 'yes' : 'no')
        . '; a link to Migrations: ' . (str_contains($dashAdmin['body'], 'admin/migrations') === true ? 'yes' : 'no')
);
brs_check(ups_setting('portal.installed_version') === UPS_OLD && ups_counts()['records'] === $before['records'], 'opening those three pages recorded nothing: only the button does', 'recorded: ' . ups_setting('portal.installed_version'));

echo "\nC. Then the upgrade file arrives\n";
file_put_contents($sqlDir . '/' . UPS_MIGRATION, "-- Written by tools/upgrade-pages-selftest.php for one run. Does nothing.\nSELECT 1;\n");
$stranger = ups_request('', 'GET', UPS_PAGE);
$member   = ups_request($jar['member'], 'GET', '/dashboard');
brs_check(ups_isHoldingPage($stranger) === true && ups_isHoldingPage($member) === true, 'CLOSED AT ONCE: the very next requests, by a stranger and by a member, get the holding page (503)', "HTTP {$stranger['status']} and {$member['status']}");
brs_check(ups_setting('portal.installed_version') === UPS_OLD && ups_recordedLines() === [], 'and nothing was recorded: the version is still the old one');
$health = ups_request('', 'GET', '/health');
$signIn = ups_request('', 'GET', '/login');
brs_check($health['status'] === 200 && $signIn['status'] === 200, 'CONTROL: /health and the sign-in page still answer while it is closed', "HTTP {$health['status']} and {$signIn['status']}");
$line = ups_healthLine($jar['root']);
brs_check(str_contains($line, 'One database upgrade is waiting, so the portal is closed to everybody except a global administrator.') === true && str_contains($line, 'press its button') === true, 'the health page\'s Migrations line says one upgrade is waiting, that the portal is closed, and what to do', $line);

$page = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(
    $page['status'] === 200 && str_contains($page['body'], UPS_MIGRATION) === true && preg_match('/Run 1 Pending Migration\s*</', $page['body']) === 1
    && str_contains($page['body'], 'id="upgrade-finish"') === false,
    'the Upgrade page is open to a global administrator, lists the waiting upgrade and offers its button',
    'HTTP ' . $page['status']
);
$ranCount = static fn (): int => (int) Brs::$writer->query("SELECT COUNT(*) FROM tblMigrations WHERE filename = '" . UPS_MIGRATION . "'")->fetch_row()[0];
$signpost = ups_request($jar['root'], 'GET', '/admin/migrations');
brs_check(
    $signpost['status'] === 200 && str_contains($signpost['body'], 'id="migrations-use-upgrade"') === true
    && preg_match('#<a class="btn btn-warning" href="/admin/upgrade">Open the Upgrade page</a>#', $signpost['body']) === 1,
    'Admin, Migrations is a signpost: it says why, and links to the Upgrade page',
    'HTTP ' . $signpost['status'] . ' ' . substr(ups_text($signpost['body']), 0, 300)
);
brs_check(
    str_contains($signpost['body'], 'name="run"') === false && str_contains($signpost['body'], UPS_MIGRATION) === false,
    'and offers nothing to run: no "Run" form and no list of files'
);
$formToken = ups_token($page['body']);
$forced    = ups_request($jar['root'], 'POST', '/admin/migrations', ['csrf_token' => $formToken, 'run' => 'all']);
$forcedOne = ups_request($jar['root'], 'POST', '/admin/migrations', ['csrf_token' => $formToken, 'run' => 'single', 'filename' => UPS_MIGRATION]);
brs_check(
    str_contains($forced['body'], 'id="migrations-use-upgrade"') === true && str_contains($forcedOne['body'], 'id="migrations-use-upgrade"') === true
    && $ranCount() === 0 && ups_setting('portal.installed_version') === UPS_OLD,
    'a form SENT to it ("run all", and "run this one") gets the signpost too, and NOTHING was run or recorded',
    "HTTP {$forced['status']} and {$forcedOne['status']}; upgrades run: " . $ranCount()
);
brs_check(ups_isHoldingPage(ups_request('', 'GET', UPS_PAGE)) === true, 'the portal is still closed after that');

$before  = ups_counts();
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => $formToken]);
brs_check(
    $pressed['status'] === 200 && $ranCount() === 1 && ups_setting('portal.installed_version') === $filesVersion
    && str_contains($pressed['body'], 'id="upgrade-version-recorded"') === true,
    'THE BUTTON runs the waiting upgrade, records the version and says the upgrade is finished',
    'HTTP ' . $pressed['status'] . '; upgrades run: ' . $ranCount() . '; recorded: ' . ups_setting('portal.installed_version')
);
brs_check(count(glob($backups . '/upgrade-*/_manifest.json') ?: []) === 1, 'it took its snapshot first', implode(', ', glob($backups . '/*') ?: []));
brs_check(
    ups_setting('portal.maintenance.message') === '' && ups_setting('portal.maintenance.active') === '0',
    'and the words "Applying database migrations" were taken away when the run ended: they are not shown the next time the portal closes',
    'stored words: "' . ups_setting('portal.maintenance.message') . '"'
);
$lines = ups_recordedLines();
brs_check(
    ups_counts()['records'] - $before['records'] === 1 && count($lines) === 1 && str_contains((string) ($lines[0] ?? ''), 'version ' . $filesVersion . ', by the Upgrade page') === true,
    'RECORDED ONCE: the recording statement ran once, and one line in the activity log says the Upgrade page recorded it',
    'statement run: ' . (ups_counts()['records'] - $before['records']) . '; lines: ' . brs_say($lines)
);
$before   = ups_counts();
$stranger = ups_request('', 'GET', UPS_PAGE);
$member   = ups_request($jar['member'], 'GET', '/dashboard');
$health   = ups_request('', 'GET', '/health');
brs_check(ups_isHoldingPage($stranger) === false && $stranger['status'] === 302 && $member['status'] === 200, 'OPEN AGAIN for a stranger and a member', "HTTP {$stranger['status']} and {$member['status']}");
brs_check(ups_counts() === $before, 'and with the versions equal again nothing is asked any more (three requests, no question)', json_encode($before) . ' then ' . json_encode(ups_counts()));
$usual = ups_request($jar['root'], 'GET', '/admin/migrations');
brs_check(str_contains($usual['body'], 'id="migrations-use-upgrade"') === false && str_contains($usual['body'], UPS_MIGRATION) === true, 'CONTROL: with the versions equal again, Admin, Migrations is its ordinary self');
brs_check(str_contains(ups_healthLine($jar['root']), 'every request asks') === false, 'and the health page\'s Migrations line says nothing more about an upgrade');
$dash = ups_request($jar['root'], 'GET', '/admin');
brs_check(
    $dash['status'] === 200 && str_contains($dash['body'], 'Admin dashboard') === true && str_contains($dash['body'], 'id="admin-upgrade-notice"') === false,
    'nor does the Admin dashboard: its notice is gone once the version is recorded',
    'HTTP ' . $dash['status']
);

echo "\nD. Files newer, nothing waiting: the button \"Finish the upgrade\"\n";
ups_setBehind();
$snapshots = count(glob($backups . '/upgrade-*', GLOB_ONLYDIR) ?: []);
$page      = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(str_contains($page['body'], 'id="upgrade-finish"') === true && ups_isHoldingPage(ups_request('', 'GET', UPS_PAGE)) === false, 'the portal is open and the Upgrade page offers the button');
unlink($backups . '/.htaccess');
$before  = ups_counts();
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($page['body'])]);
$lines   = ups_recordedLines();
brs_check(
    $pressed['status'] === 200 && ups_setting('portal.installed_version') === $filesVersion
    && str_contains($pressed['body'], 'id="upgrade-version-recorded"') === true && str_contains($pressed['body'], 'id="upgrade-finish"') === false,
    'pressing it records the version and says the upgrade is finished',
    'HTTP ' . $pressed['status'] . '; recorded: ' . ups_setting('portal.installed_version')
);
brs_check(ups_counts()['records'] - $before['records'] === 1 && count($lines) === 1, 'once: the recording statement ran once, with one line in the activity log', 'statement run: ' . (ups_counts()['records'] - $before['records']) . '; lines: ' . count($lines));
brs_check(count(glob($backups . '/upgrade-*', GLOB_ONLYDIR) ?: []) === $snapshots, 'it took NO snapshot: nothing was about to change', implode(', ', glob($backups . '/*') ?: []));
brs_check(
    str_contains($pressed['body'], 'id="upgrade-secrets"') === true && is_file($backups . '/.htaccess') === true && str_contains($pressed['body'], 'id="upgrade-private-folders"') === true,
    'it still checked the stored secrets, and put back the "refuse everything" file that was missing, and says so'
);
$before = ups_counts();
ups_request('', 'GET', UPS_PAGE);
ups_request($jar['member'], 'GET', '/dashboard');
brs_check(ups_counts() === $before, 'and that stopped the asking: two more requests, no question');
// Pressed AGAIN, with nothing left to record (the form sent by hand: the page offers none now).
$again = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token(ups_request($jar['root'], 'GET', '/admin/maintenance/backup')['body'])]);
brs_check(
    $again['status'] === 200 && ups_setting('portal.installed_version') === $filesVersion && count(ups_recordedLines()) === 1,
    'pressed again with nothing left to record: the version is as it was, and NO second line is written to the activity log',
    'HTTP ' . $again['status'] . '; lines: ' . count(ups_recordedLines())
);

// The same with the portal closed by its own switch, for some other reason.
ups_setBehind();
ups_set('portal.maintenance.active', '1');
$stranger = ups_request('', 'GET', UPS_PAGE);
$page     = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(ups_isHoldingPage($stranger) === true && str_contains($page['body'], 'id="upgrade-finish"') === true, 'with the portal closed by its own switch: closed, and the Upgrade page still offers "Finish the upgrade"', 'HTTP ' . $stranger['status']);
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($page['body'])]);
brs_check(
    ups_setting('portal.installed_version') === $filesVersion && ups_setting('portal.maintenance.active') === '0' && ups_isHoldingPage(ups_request('', 'GET', UPS_PAGE)) === false,
    'pressing it records the version, switches the portal on again, and a stranger gets the portal',
    'recorded: ' . ups_setting('portal.installed_version') . '; switch: ' . ups_setting('portal.maintenance.active')
);

echo "\nN. The card for accounts with no organisation (#1138 item 7)\n";
// An account emptied by an erasure has no membership BECAUSE the erasure
// deleted them, so it must not be counted; an ordinary member with none must.
// The card only appears after a run that applied an upgrade file, so one is
// written here. The portal has ONE organisation in this database, which is the
// case the old wording got wrong ("more than one organisation").
$tomb = '[Deleted User]';   // GdprEraser::TOMBSTONE_NAME; the class is not loaded in this script, and a changed constant makes check N1 go red
Brs::$writer->prepare('INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin) VALUES (?, ?, ?, 0, 0, 0)')
    ->execute([UPS_ERASED, $tomb, 'deleted-' . UPS_ERASED . '@example.invalid']);
$sitesHeld = (int) Brs::$writer->query('SELECT COUNT(*) FROM tblSites')->fetch_row()[0];
ups_setBehind();
file_put_contents($sqlDir . '/' . UPS_WAITS, "-- Written by tools/upgrade-pages-selftest.php for one run. Does nothing.\nSELECT 1;\n");
$page    = ups_request($jar['root'], 'GET', '/admin/upgrade');
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($page['body'])]);
brs_check(
    $pressed['status'] === 200 && str_contains($pressed['body'], 'Accounts with no organisation') === false,
    'ONE ERASED ACCOUNT with no membership, nothing else: the card does not appear',
    'HTTP ' . $pressed['status'] . '; organisations: ' . $sitesHeld
);
Brs::$writer->query("DELETE FROM tblMigrations WHERE filename = '" . UPS_WAITS . "'");
Brs::$writer->prepare('INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin) VALUES (?, ?, ?, 1, 0, 0)')
    ->execute([UPS_ORPHAN, 'Olly Orphan', 'u' . UPS_ORPHAN . '.upgrade@selftest.invalid']);
ups_setBehind();
$page    = ups_request($jar['root'], 'GET', '/admin/upgrade');
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($page['body'])]);
$said    = ups_text($pressed['body']);
brs_check(
    $sitesHeld === 1 && str_contains($said, 'Accounts with no organisation') === true && str_contains($said, '1 account still belongs to no organisation') === true,
    'AN ORDINARY MEMBER with no membership: the card appears and counts ONE (the erased account is not counted)',
    'organisations: ' . $sitesHeld . '; ' . substr($said, (int) strpos($said, 'Accounts with no organisation'), 300)
);
brs_check(
    str_contains($said, 'more than one organisation') === false && str_contains($said, 'A likely reason is that somebody was removed from the organisation.') === true
    && str_contains($said, 'calendar subscription stops working') === true,
    'on a ONE-organisation portal the card does not claim there is more than one organisation, and says what is true of the account'
);
// An account with no membership STILL SIGNS IN on a one-organisation portal (multisite off), so the
// card must never say nobody can open it or that it cannot sign in. With the old clause put back in
// upgrade.php by hand, this check goes red.
brs_check(
    preg_match('/nobody can open|cannot (sign|log) in|can\'?not (sign|log) in|can\'t (sign|log) in|locked out/i', $said) !== 1,
    'and the card does not claim the account cannot sign in or cannot be opened'
);
unlink($sqlDir . '/' . UPS_WAITS);
Brs::$writer->query("DELETE FROM tblMigrations WHERE filename = '" . UPS_WAITS . "'");
Brs::$writer->query('DELETE FROM tblUsers WHERE userID IN (' . UPS_ERASED . ', ' . UPS_ORPHAN . ')');

echo "\nE. The portal cannot tell whether an upgrade is waiting\n";
$otherToken = ups_token(ups_request($jar['root'], 'GET', '/admin/maintenance/backup')['body']);
ups_setBehind();
chmod($sqlDir, 0000);
clearstatcache();
$stranger = ups_request('', 'GET', UPS_PAGE);
$member   = ups_request($jar['member'], 'GET', '/dashboard');
$page     = ups_request($jar['root'], 'GET', '/admin/upgrade');
$line     = ups_healthLine($jar['root']);
$sent     = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => $otherToken]);
chmod($sqlDir, 0700);
clearstatcache();
brs_check(ups_isHoldingPage($stranger) === true && ups_isHoldingPage($member) === true, 'with the _sql folder unreadable: closed for a stranger and a member', "HTTP {$stranger['status']} and {$member['status']}");
$box = ups_cannotTellBox($page['body']);
brs_check(
    $box['cause'] === 'folder' && str_contains($box['words'], 'The portal is closed to everybody else, because it could not tell whether a database upgrade is waiting') === true
    && str_contains($box['words'], '_sql, beside _core') === true && str_contains($box['words'], 'is missing or cannot be read') === true
    && str_contains($box['advice'], 'check that the folder _sql is beside _core') === true,
    'the Upgrade page says it could not tell, why, and what to do about the FOLDER',
    json_encode($box)
);
brs_check(str_contains($line, 'could not tell whether a database upgrade is waiting, so it is closed') === true, 'and so does the health page\'s Migrations line', $line);
brs_check(ups_offersAButton($page['body']) === false, 'the Upgrade page offers no button: there is nothing it could safely run');
brs_check(
    $sent['status'] === 302 && ups_setting('portal.installed_version') === UPS_OLD && ups_recordedLines() === [],
    'a form SENT to it all the same runs nothing: it is sent back, and the version is still the old one',
    'HTTP ' . $sent['status'] . '; recorded: ' . ups_setting('portal.installed_version')
);

Brs::$writer->query('RENAME TABLE tblMigrations TO tblZzUpsSetAside');
$stranger = ups_request('', 'GET', UPS_PAGE);
$recorded = ups_setting('portal.installed_version');
$page     = ups_request($jar['root'], 'GET', '/admin/upgrade');
Brs::$writer->query('DROP TABLE IF EXISTS tblMigrations');   // the Upgrade page makes an empty one
Brs::$writer->query('RENAME TABLE tblZzUpsSetAside TO tblMigrations');
brs_check(ups_isHoldingPage($stranger) === true && $recorded === UPS_OLD, 'with the table of applied upgrades missing: closed, and nothing recorded', 'HTTP ' . $stranger['status'] . '; recorded: ' . $recorded);
$box = ups_cannotTellBox($page['body']);
brs_check(
    $box['cause'] === 'table-missing' && str_contains($box['words'], '(the table tblMigrations) is missing') === true,
    'and the Upgrade page says that table is MISSING',
    json_encode($box)
);
brs_check(
    str_contains($box['advice'], 'The table was missing from the database') === true && str_contains($box['advice'], 'Press the button below') === true
    && str_contains($box['advice'], 'unpack the package again') === false && str_contains($box['advice'], '_sql') === false
    && preg_match('/Run \d+ Pending Migrations\s*</', $page['body']) === 1,
    'ITS ADVICE IS FOR THAT CAUSE: the files are fine, press the button below (which is there); it does not send the reader to the _sql folder',
    $box['advice']
);
$stranger = ups_request('', 'GET', UPS_PAGE);
brs_check(
    ups_isHoldingPage($stranger) === false && $stranger['status'] === 302 && ups_setting('portal.installed_version') === UPS_OLD,
    'CONTROL: with both back, the next request gets the portal, and the version is STILL not recorded',
    'HTTP ' . $stranger['status'] . '; recorded: ' . ups_setting('portal.installed_version')
);

// The sections below were added after the second check of the gate. Each one
// starts from "version behind" or says otherwise, and puts back what it makes.
$otherTokenFor = static fn (string $who, string $page = '/admin/maintenance/backup'): string => ups_token(ups_request($jar[$who], 'GET', $page)['body']);
$recordedAs    = static fn (string $name): int => (int) Brs::$writer->query("SELECT COUNT(*) FROM tblMigrations WHERE filename = '" . $name . "'")->fetch_row()[0];

echo "\nF. A database upgrade that fails half way\n";
ups_setBehind();
ups_set('portal.maintenance.active', '0');
$firstStatement = "INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, '" . UPS_HALF . "', 'ran', '', 0) ON DUPLICATE KEY UPDATE settingValue = 'ran';\n";
file_put_contents($sqlDir . '/' . UPS_FAILS, "-- Written by tools/upgrade-pages-selftest.php for one run. Its second statement fails on purpose.\n" . $firstStatement . 'SELECT * FROM ' . UPS_NO_TABLE . ";\n");
$page    = ups_request($jar['root'], 'GET', '/admin/upgrade');
$before  = ups_counts();
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($page['body'])]);
brs_check(
    $pressed['status'] === 200 && str_contains($pressed['body'], '<span class="badge bg-danger">Failed</span>') === true && str_contains($pressed['body'], UPS_NO_TABLE) === true,
    'the button is pressed: the page says the upgrade FAILED, and gives the database\'s reason',
    'HTTP ' . $pressed['status']
);
brs_check(
    ups_setting('portal.installed_version') === UPS_OLD && ups_counts()['records'] === $before['records'] && ups_recordedLines() === []
    && str_contains($pressed['body'], 'id="upgrade-version-recorded"') === false,
    'NOTHING IS RECORDED: the version is still the old one, the recording statement did not run, and the page does not say the upgrade is finished',
    'recorded: ' . ups_setting('portal.installed_version') . '; statement run: ' . (ups_counts()['records'] - $before['records'])
);
$stranger = ups_request('', 'GET', UPS_PAGE);
$member   = ups_request($jar['member'], 'GET', '/dashboard');
brs_check(ups_isHoldingPage($stranger) === true && ups_isHoldingPage($member) === true, 'THE PORTAL IS STILL CLOSED for a stranger and a member', "HTTP {$stranger['status']} and {$member['status']}");
// 🗣️ AND IT SAYS SO. Checked HERE, because this is the one moment in the whole
//    test where the portal is genuinely closed by a WAITING UPGRADE: a
//    migration has failed half way, so something is still waiting. By the end
//    of the test every migration is recorded and `Maintenance::isActive()`
//    correctly answers false, which is why my first attempt to check this at
//    the end got a 302 — the portal was open. A fixture in which the branch
//    cannot be taken tests nothing, and that one could not.
brs_check(
    str_contains($stranger['body'], 'This update needs an administrator to finish it.') === true
    && str_contains($stranger['body'], 'closed at the moment') === false
    && str_contains($stranger['body'], 'complete the upgrade') === true,
    'CLOSED BY A WAITING UPGRADE: the holding page says an upgrade, not that somebody switched it off (#583 item f)',
    'says-flag-words=' . (str_contains($stranger['body'], 'closed at the moment') ? 'yes' : 'no')
);
brs_check(
    preg_match('/Run 1 Pending Migration\s*</', $pressed['body']) === 1 && ups_token($pressed['body']) !== '' && $recordedAs(UPS_FAILS) === 0,
    'the button is offered again, and the file is not counted as applied'
);
brs_check(
    ups_setting('portal.maintenance.message') === '' && str_contains($stranger['body'], 'Applying database migrations') === false,
    'the holding page no longer says "Applying database migrations — please wait": nothing is being applied',
    'stored words: "' . ups_setting('portal.maintenance.message') . '"'
);
brs_check(ups_setting(UPS_HALF) === 'ran', 'CONTROL: the file\'s first statement did run, so this really was a failure half way');
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($pressed['body'])]);
brs_check(
    str_contains($pressed['body'], '<span class="badge bg-danger">Failed</span>') === true && ups_setting('portal.installed_version') === UPS_OLD
    && ups_isHoldingPage(ups_request('', 'GET', UPS_PAGE)) === true,
    'pressed again without mending it: failed again, still nothing recorded, still closed'
);
file_put_contents($sqlDir . '/' . UPS_FAILS, "-- Written by tools/upgrade-pages-selftest.php for one run. Mended.\n" . $firstStatement . "SELECT 1;\n");
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($pressed['body'])]);
$stranger = ups_request('', 'GET', UPS_PAGE);
brs_check(
    str_contains($pressed['body'], 'id="upgrade-version-recorded"') === true && ups_setting('portal.installed_version') === $filesVersion && $recordedAs(UPS_FAILS) === 1
    && count(ups_recordedLines()) === 1 && ups_isHoldingPage($stranger) === false && ups_setting('portal.maintenance.active') === '0',
    'with the file mended, the button finishes it: recorded once, and the portal is open',
    'recorded: ' . ups_setting('portal.installed_version') . '; lines: ' . count(ups_recordedLines()) . '; HTTP ' . $stranger['status']
);
unlink($sqlDir . '/' . UPS_FAILS);
Brs::$writer->query("DELETE FROM tblMigrations WHERE filename = '" . UPS_FAILS . "'");
Brs::$writer->query("DELETE FROM tblSettings WHERE settingKey = '" . UPS_HALF . "'");

echo "\nG. A _sql folder that holds no numbered file\n";
ups_setBehind();
rename($sqlDir, $child . '/web/_sql-set-aside');
mkdir($sqlDir, 0700);
copy($child . '/web/_sql-set-aside/full_schema.sql', $sqlDir . '/full_schema.sql');   // the folder is there, and not empty
clearstatcache();
$stranger = ups_request('', 'GET', UPS_PAGE);
$member   = ups_request($jar['member'], 'GET', '/dashboard');
$page     = ups_request($jar['root'], 'GET', '/admin/upgrade');
unlink($sqlDir . '/full_schema.sql');
rmdir($sqlDir);
rename($child . '/web/_sql-set-aside', $sqlDir);
clearstatcache();
brs_check(ups_isHoldingPage($stranger) === true && ups_isHoldingPage($member) === true, 'CLOSED for a stranger and a member: an upload that has not finished is not "nothing waiting"', "HTTP {$stranger['status']} and {$member['status']}");
$box = ups_cannotTellBox($page['body']);
brs_check(
    $box['cause'] === 'folder-empty' && str_contains($box['words'], 'holds none, so the upload of the portal\'s files looks unfinished') === true
    && str_contains($box['advice'], 'unpack the package again') === true && ups_offersAButton($page['body']) === false,
    'the Upgrade page says the folder holds none, what to do, and offers no button',
    json_encode($box)
);
brs_check(ups_setting('portal.installed_version') === UPS_OLD, 'and nothing was recorded');

echo "\nH. A recorded name that no file has, beside a file that is waiting\n";
ups_setBehind();
Brs::$writer->query("INSERT INTO tblMigrations (filename) VALUES ('" . UPS_PHANTOM . "')");
file_put_contents($sqlDir . '/' . UPS_WAITS, "-- Written by tools/upgrade-pages-selftest.php for one run. Does nothing.\nSELECT 1;\n");
$files    = count(glob($sqlDir . '/[0-9][0-9][0-9]_*.sql') ?: []);
$recorded = (int) Brs::$writer->query('SELECT COUNT(*) FROM tblMigrations')->fetch_row()[0];
brs_check($files === $recorded, 'CONTROL: there are exactly as many numbered files as recorded names (so counting them would say "nothing waiting")', "files: {$files}; recorded: {$recorded}");
$stranger = ups_request('', 'GET', UPS_PAGE);
$page     = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(ups_isHoldingPage($stranger) === true, 'CLOSED: the waiting file is found by its NAME', 'HTTP ' . $stranger['status']);
brs_check(str_contains($page['body'], UPS_WAITS) === true && preg_match('/Run 1 Pending Migration\s*</', $page['body']) === 1, 'and the Upgrade page lists exactly that one file as waiting');
unlink($sqlDir . '/' . UPS_WAITS);
$stranger = ups_request('', 'GET', UPS_PAGE);
brs_check(ups_isHoldingPage($stranger) === false && $stranger['status'] === 302, 'CONTROL: with the file gone and only the extra name left, the portal is open (a name with no file is nothing to run)', 'HTTP ' . $stranger['status']);
Brs::$writer->query("DELETE FROM tblMigrations WHERE filename = '" . UPS_PHANTOM . "'");

echo "\nI. A recorded version AHEAD of the files', and one never recorded\n";
foreach (['99.0.0' => 'AHEAD of the files\' (an older package put back over a newer database)', '' => 'never recorded (an installation from before versions were recorded)'] as $value => $what) {
    ups_set('portal.installed_version', (string) $value);
    $before   = ups_counts();
    $stranger = ups_request('', 'GET', UPS_PAGE);
    $member   = ups_request($jar['member'], 'GET', '/dashboard');
    $after    = ups_counts();
    $page     = ups_request($jar['root'], 'GET', '/admin/upgrade');
    brs_check(
        $stranger['status'] === 302 && $member['status'] === 200 && $after === $before,
        'recorded version ' . $what . ': open, and NOTHING is asked',
        "HTTP {$stranger['status']} and {$member['status']}; " . json_encode($before) . ' then ' . json_encode($after)
    );
    brs_check(
        ups_offersAButton($page['body']) === false && str_contains(ups_healthLine($jar['root']), 'every request asks') === false
        && ups_setting('portal.installed_version') === (string) $value,
        'and the Upgrade page offers no button, the health page says nothing of an upgrade, and the recorded version is left as it is'
    );
}

echo "\nJ. The table of applied upgrades is there, and cannot be read\n";
ups_setBehind();
Brs::$writer->query('ALTER TABLE tblMigrations RENAME COLUMN filename TO filenameSetAside');
$stranger = ups_request('', 'GET', UPS_PAGE);
$page     = ups_request($jar['root'], 'GET', '/admin/upgrade');
$line     = ups_healthLine($jar['root']);
$sent     = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => $otherTokenFor('root')]);
$box      = ups_cannotTellBox($page['body']);
brs_check(ups_isHoldingPage($stranger) === true, 'closed for a stranger', 'HTTP ' . $stranger['status']);
brs_check(
    $page['status'] === 200 && str_contains($page['body'], '<h1 class="h3 mb-4">Upgrade Portal</h1>') === true,
    'THE UPGRADE PAGE IS DRAWN (it used to be "Server Error", HTTP 500)',
    'HTTP ' . $page['status'] . ' ' . substr(ups_text($page['body']), 0, 160)
);
brs_check(
    $box['cause'] === 'table-unreadable' && str_contains($box['words'], '(the table tblMigrations) is there but could not be read. The database said:') === true
    && str_contains($box['words'], 'filename') === true,
    'it says the table is there but could not be read, with the database\'s own words',
    json_encode($box)
);
brs_check(
    str_contains($box['advice'], 'no button is offered here') === true && str_contains($box['advice'], 'still has full rights to its database') === true
    && str_contains($box['advice'], 'put the table tblMigrations back from a backup') === true && str_contains($box['advice'], 'unpack the package again') === false,
    'ITS ADVICE IS FOR THAT CAUSE: the database user\'s rights, then the table from a backup; not the _sql folder',
    $box['advice']
);
brs_check(ups_offersAButton($page['body']) === false, 'and it offers no button that could make things worse');
brs_check(str_contains($line, 'could not tell whether a database upgrade is waiting, so it is closed') === true, 'the health page, which sends the administrator there, says it could not tell', $line);
brs_check(
    $sent['status'] === 302 && ups_setting('portal.installed_version') === UPS_OLD && ups_recordedLines() === [],
    'a form SENT to the page all the same runs nothing and records nothing',
    'HTTP ' . $sent['status'] . '; recorded: ' . ups_setting('portal.installed_version')
);
// The same table, with the versions EQUAL: the gate has no reason to ask, and the page must still be drawn.
ups_set('portal.installed_version', $filesVersion);
$stranger = ups_request('', 'GET', UPS_PAGE);
$page     = ups_request($jar['root'], 'GET', '/admin/upgrade');
$box      = ups_cannotTellBox($page['body']);
Brs::$writer->query('ALTER TABLE tblMigrations RENAME COLUMN filenameSetAside TO filename');
brs_check(
    $stranger['status'] === 302 && $page['status'] === 200 && $box['cause'] === 'table-unreadable'
    && str_contains($box['words'], 'This page could not tell whether a database upgrade is waiting') === true
    && str_contains($box['words'], 'The portal is closed') === false && ups_offersAButton($page['body']) === false,
    'with the versions EQUAL the portal is open, and the page is still drawn: it says that IT could not tell, does not say the portal is closed, and offers no button',
    'HTTP ' . $stranger['status'] . ' and ' . $page['status'] . '; ' . json_encode($box)
);

echo "\nK. An upgrade file that records itself, and then fails\n";
ups_setBehind();
file_put_contents($sqlDir . '/' . UPS_SELF, "-- Written by tools/upgrade-pages-selftest.php for one run. It records itself, then fails on purpose.\n"
    . "INSERT INTO tblMigrations (filename) VALUES ('" . UPS_SELF . "') ON DUPLICATE KEY UPDATE filename = filename;\nSELECT * FROM " . UPS_NO_TABLE . ";\n");
$page    = ups_request($jar['root'], 'GET', '/admin/upgrade');
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($page['body'])]);
$notice  = preg_match('/<p id="upgrade-notice">(.*?)<\/p>/s', $pressed['body'], $found) === 1 ? ups_text($found[1]) : '(no such sentence)';
brs_check(
    str_contains($pressed['body'], '<span class="badge bg-danger">Failed</span>') === true && $recordedAs(UPS_SELF) === 1 && ups_setting('portal.installed_version') === UPS_OLD,
    'CONTROL: it failed, nothing was recorded as the version, and the file did record itself (so nothing is listed as waiting any more)'
);
brs_check(
    str_contains($notice, 'No database upgrade is waiting') === true && str_contains($notice, 'One database upgrade is waiting') === false
    && str_contains($notice, 'so the portal is closed') === false,
    'the card under the results says what is true NOW (nothing is waiting), not the sentence from before the run (one is waiting, the portal is closed)',
    $notice
);
unlink($sqlDir . '/' . UPS_SELF);
Brs::$writer->query("DELETE FROM tblMigrations WHERE filename = '" . UPS_SELF . "'");
ups_set('portal.maintenance.active', '0');

echo "\nL. Admin, Migrations, and an administrator of one organisation\n";
ups_set('portal.installed_version', $filesVersion);   // the versions EQUAL: the page's ordinary state
file_put_contents($sqlDir . '/' . UPS_EQUAL, "-- Written by tools/upgrade-pages-selftest.php for one run. Does nothing.\nSELECT 1;\n");
$refusedBefore = ups_lines('MigrationsRefused', UPS_ADMIN);
$adminPage     = ups_request($jar['admin'], 'GET', '/admin');
$asAdmin       = ups_request($jar['admin'], 'GET', '/admin/migrations');
brs_check($adminPage['status'] === 200, 'CONTROL: the administrator of one organisation does get the Admin area', 'HTTP ' . $adminPage['status']);
brs_check(
    $asAdmin['status'] === 403 && str_contains($asAdmin['body'], 'id="migrations-global-only"') === true
    && str_contains(ups_text($asAdmin['body']), 'This page is for a global administrator only.') === true
    && str_contains($asAdmin['body'], 'name="run"') === false && str_contains($asAdmin['body'], UPS_EQUAL) === false,
    'but is REFUSED at Admin, Migrations, in words: 403, "for a global administrator only", nothing to run and no list of files',
    'HTTP ' . $asAdmin['status'] . ' ' . substr(ups_text($asAdmin['body']), 0, 200)
);
// Each form with a token of its own, and a good one: a form token works once,
// so a second form sent with the first one's token would be turned away for
// that, whatever this page did.
$token  = $otherTokenFor('admin', '/settings');
$forced = ups_request($jar['admin'], 'POST', '/admin/migrations', ['csrf_token' => $token, 'run' => 'single', 'filename' => UPS_EQUAL]);
$tokenAll  = $otherTokenFor('admin', '/settings');
$forcedAll = ups_request($jar['admin'], 'POST', '/admin/migrations', ['csrf_token' => $tokenAll, 'run' => 'all']);
brs_check(
    $token !== '' && $tokenAll !== '' && $forced['status'] === 403 && $forcedAll['status'] === 403
    && str_contains($forced['body'], 'id="migrations-global-only"') === true && str_contains($forcedAll['body'], 'id="migrations-global-only"') === true
    && $recordedAs(UPS_EQUAL) === 0,
    'a form SENT by them ("run this one", and "run all") is refused too, and the waiting file was NOT run',
    "HTTP {$forced['status']} and {$forcedAll['status']}; run: " . $recordedAs(UPS_EQUAL)
);
$asMember = ups_request($jar['member'], 'GET', '/admin/migrations');
brs_check($asMember['status'] === 403 && str_contains($asMember['body'], 'name="run"') === false, 'a member is refused as well', 'HTTP ' . $asMember['status']);
brs_check(
    ups_lines('MigrationsRefused', UPS_ADMIN) - $refusedBefore === 3,
    'and each of that administrator\'s three refusals is written to the activity log',
    'lines: ' . (ups_lines('MigrationsRefused', UPS_ADMIN) - $refusedBefore)
);
$asRoot = ups_request($jar['root'], 'GET', '/admin/migrations');
brs_check(
    $asRoot['status'] === 200 && str_contains($asRoot['body'], 'id="migrations-global-only"') === false && str_contains($asRoot['body'], UPS_EQUAL) === true
    && str_contains($asRoot['body'], 'name="run"') === true,
    'CONTROL: a global administrator still gets the page, with the waiting file and its Run button',
    'HTTP ' . $asRoot['status']
);
$ranByRoot = ups_request($jar['root'], 'POST', '/admin/migrations', ['csrf_token' => ups_token($asRoot['body']), 'run' => 'single', 'filename' => UPS_EQUAL]);
brs_check($ranByRoot['status'] === 200 && $recordedAs(UPS_EQUAL) === 1, 'and can run it there, as that page\'s own header says, with the versions equal', 'HTTP ' . $ranByRoot['status'] . '; run: ' . $recordedAs(UPS_EQUAL));
unlink($sqlDir . '/' . UPS_EQUAL);
Brs::$writer->query("DELETE FROM tblMigrations WHERE filename = '" . UPS_EQUAL . "'");

echo "\nM. One organisation's own row for the recorded version, and the Settings page\n";
ups_setBehind();
Brs::$writer->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (1, 'portal.installed_version', ?, '', 0)")->execute([$filesVersion]);
file_put_contents($sqlDir . '/' . UPS_WAITS, "-- Written by tools/upgrade-pages-selftest.php for one run. Does nothing.\nSELECT 1;\n");
$stranger = ups_request('', 'GET', UPS_PAGE);
$member   = ups_request($jar['member'], 'GET', '/dashboard');
brs_check(
    ups_isHoldingPage($stranger) === true && ups_isHoldingPage($member) === true,
    'the installation\'s row says the old version, ONE ORGANISATION\'S OWN ROW says the new one, and a file is waiting: CLOSED. The organisation\'s row does not count',
    "HTTP {$stranger['status']} and {$member['status']}"
);
unlink($sqlDir . '/' . UPS_WAITS);
$page = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(str_contains($page['body'], 'id="upgrade-finish"') === true, 'and with nothing waiting the Upgrade page still offers "Finish the upgrade": the version is behind by the installation\'s own row');
Brs::$writer->query("DELETE FROM tblSettings WHERE settingKey = 'portal.installed_version' AND siteID IS NOT NULL");

// The Settings page: change, add, delete. Each must be refused, for a global
// administrator too. EVERY FORM IS SENT WITH A TOKEN OF ITS OWN: a form token
// works once. On this section's first run one token was used for all four
// forms, the last three were turned away for an expired token, and "the row
// is unchanged" passed without proving anything. So a refusal is recognised
// here by the words the page then shows, and a control comes first.
$versionRows = static fn (): array => Brs::$writer->query("SELECT settingID, siteID, settingValue FROM tblSettings WHERE settingKey = 'portal.installed_version' ORDER BY settingID")->fetch_all(MYSQLI_ASSOC);
$rowsBefore  = $versionRows();
$rowId       = (int) ($rowsBefore[0]['settingID'] ?? 0);
$settings    = ups_request($jar['root'], 'GET', '/settings?topic=advanced');
brs_check(
    count($rowsBefore) === 1 && $settings['status'] === 200 && str_contains($settings['body'], '>Recorded by the Upgrade page</a>') === true
    && preg_match('/data-key="portal\.installed_version"/', $settings['body']) !== 1,
    'the Settings page lists the setting with "Recorded by the Upgrade page" in place of its Edit and Delete buttons',
    'HTTP ' . $settings['status'] . '; rows: ' . count($rowsBefore)
);
/** One form sent to the Settings pages by the global administrator, with a fresh token; and what the page says afterwards. */
$sendToSettings = static function (string $path, array $fields) use ($jar): array {
    $token  = ups_token(ups_request($jar['root'], 'GET', '/settings?topic=advanced')['body']);
    $answer = ups_request($jar['root'], 'POST', $path, ['csrf_token' => $token] + $fields);
    return ['status' => $token === '' ? 0 : $answer['status'], 'said' => ups_text(ups_request($jar['root'], 'GET', '/settings?topic=advanced')['body'])];
};
$refusedInWords = static fn (array $answer): bool => $answer['status'] === 302
    && str_contains($answer['said'], 'It cannot be added, changed or deleted here.') === true
    && str_contains($answer['said'], 'That setting belongs to the upgrade') === true;

$controlRow = static fn (): ?array => Brs::$writer->query("SELECT settingID, settingValue FROM tblSettings WHERE settingKey = '" . UPS_CONTROL . "'")->fetch_assoc() ?: null;
$sendToSettings('/settings/save', ['settingID' => '0', 'settingKey' => UPS_CONTROL, 'settingValue' => 'one']);
$made = $controlRow();
$sendToSettings('/settings/save', ['settingID' => (string) ($made['settingID'] ?? 0), 'settingKey' => UPS_CONTROL, 'settingValue' => 'two']);
$changedTo = $controlRow()['settingValue'] ?? null;
$sendToSettings('/settings', ['action' => 'delete', 'settingID' => (string) ($made['settingID'] ?? 0)]);
brs_check(
    ($made['settingValue'] ?? null) === 'one' && $changedTo === 'two' && $controlRow() === null,
    'CONTROL: sent in exactly this way, an ordinary setting IS added, changed and deleted',
    'added as: ' . brs_say($made['settingValue'] ?? null) . '; changed to: ' . brs_say($changedTo) . '; still there: ' . ($controlRow() === null ? 'no' : 'yes')
);

$updateRefused = ups_lines('SettingsUpdateRefused', UPS_ROOT);
$deleteRefused = ups_lines('SettingsDeleteRefused', UPS_ROOT);
$changed = $sendToSettings('/settings/save', ['settingID' => (string) $rowId, 'settingKey' => 'portal.installed_version', 'settingValue' => '99.0.0']);
brs_check(
    $refusedInWords($changed) === true && $versionRows() === $rowsBefore,
    'CHANGING it there is refused, for a global administrator too: the row is as it was, and the page says why and points to the Upgrade page',
    'HTTP ' . $changed['status'] . '; rows: ' . json_encode($versionRows())
);
$added         = $sendToSettings('/settings/save', ['settingID' => '0', 'settingKey' => 'portal.installed_version', 'settingValue' => '99.0.0']);
$addedCapitals = $sendToSettings('/settings/save', ['settingID' => '0', 'settingKey' => 'Portal.Installed_Version', 'settingValue' => '99.0.0']);
brs_check(
    $refusedInWords($added) === true && $refusedInWords($addedCapitals) === true && $versionRows() === $rowsBefore,
    'ADDING it (as an organisation\'s own row; and written with capitals) is refused in the same words: there is still one row, unchanged',
    "HTTP {$added['status']} and {$addedCapitals['status']}; rows: " . json_encode($versionRows())
);
$deleted = $sendToSettings('/settings', ['action' => 'delete', 'settingID' => (string) $rowId]);
brs_check(
    $refusedInWords($deleted) === true && $versionRows() === $rowsBefore,
    'DELETING it is refused in the same words: the row is still there',
    'HTTP ' . $deleted['status'] . '; rows: ' . json_encode($versionRows())
);
brs_check(
    ups_lines('SettingsUpdateRefused', UPS_ROOT) - $updateRefused === 3 && ups_lines('SettingsDeleteRefused', UPS_ROOT) - $deleteRefused === 1,
    'and the four refusals are written to the activity log',
    'update refusals: ' . (ups_lines('SettingsUpdateRefused', UPS_ROOT) - $updateRefused) . '; delete refusals: ' . (ups_lines('SettingsDeleteRefused', UPS_ROOT) - $deleteRefused)
);

echo "\nU1. Versions equal, no recorded newest file, one upgrade waiting\n";
ups_set('portal.installed_version', $filesVersion);
ups_set('portal.maintenance.active', '0');
ups_setMark(null);
Brs::$writer->query("DELETE FROM tblMigrations WHERE filename = '" . UPS_MIGRATION . "'");
$stranger = ups_request('', 'GET', UPS_PAGE);
$calendar = ups_request('', 'GET', '/calendar');
$member   = ups_request($jar['member'], 'GET', '/dashboard');
brs_check(
    ups_isHoldingPage($stranger) === true && ups_isHoldingPage($calendar) === true && ups_isHoldingPage($member) === true,
    'CLOSED though the version number is the same: a stranger (the dashboard, and /calendar) and a member get the holding page',
    "HTTP {$stranger['status']}, {$calendar['status']}, {$member['status']}"
);
brs_check(
    str_contains($stranger['body'], 'This update needs an administrator to finish it.') === true && str_contains($stranger['body'], 'After signing in you are taken to the Upgrade page.') === true,
    'and the holding page says an upgrade, and where a global administrator is taken after signing in'
);
$line = ups_healthLine($jar['root']);
brs_check(
    str_contains($line, 'The database has not recorded the newest upgrade files on the server (the version number is the same, ' . $filesVersion . ', as happens with test copies).') === true
    && str_contains($line, 'One database upgrade is waiting, so the portal is closed') === true,
    'the health page says why: the newest upgrade files are not recorded, and one upgrade is waiting',
    $line
);

echo "\nU6. A global administrator signs in while that upgrade waits\n";
$rootJar = $child . '/jar-root-during-upgrade.txt';
$answer  = ups_request($rootJar, 'POST', '/login', ['csrf_token' => ups_token(ups_request($rootJar, 'GET', '/login')['body']), 'username' => 'selftest-upgrade-root', 'password' => $password]);
$path    = '/login';
$trail   = [];
for ($hop = 0; $hop < 6 && in_array($answer['status'], [301, 302, 303], true) === true && $answer['location'] !== ''; $hop++) {
    $path    = (string) parse_url($answer['location'], PHP_URL_PATH);
    $trail[] = $path;
    $answer  = ups_request($rootJar, 'GET', $path);
}
brs_check(
    $path === '/admin/upgrade' && $answer['status'] === 200 && str_contains($answer['body'], UPS_MIGRATION) === true,
    'signing in ENDS ON THE UPGRADE PAGE (HTTP 200, listing the waiting upgrade), not on a server error',
    'HTTP ' . $answer['status'] . ' at ' . $path . '; redirects: ' . implode(' -> ', $trail)
);
$home = ups_request($rootJar, 'GET', '/');
$dash = ups_request($rootJar, 'GET', '/dashboard');
brs_check(
    $home['status'] === 302 && $home['location'] === '/admin/upgrade' && $dash['status'] === 302 && $dash['location'] === '/admin/upgrade',
    'and "/" and "/dashboard" both send a global administrator there (302)',
    "/ {$home['status']} {$home['location']}; /dashboard {$dash['status']} {$dash['location']}"
);
$elsewhere = ups_request($rootJar, 'GET', '/admin/maintenance/health');
brs_check($elsewhere['status'] === 200, 'CONTROL: only those two: another page is drawn for them as usual', 'HTTP ' . $elsewhere['status'] . ' ' . $elsewhere['location']);

echo "\nU7. An administrator of one organisation, in the same state\n";
$adminHome = ups_request($jar['admin'], 'GET', '/');
$adminDash = ups_request($jar['admin'], 'GET', '/dashboard');
brs_check(
    ups_isHoldingPage($adminHome) === true && ups_isHoldingPage($adminDash) === true && $adminHome['location'] === '' && $adminDash['location'] === '',
    'gets the holding page at "/" and at "/dashboard", and is not sent to the Upgrade page',
    "/ {$adminHome['status']} {$adminHome['location']}; /dashboard {$adminDash['status']} {$adminDash['location']}"
);

echo "\nU1, finished\n";
$page    = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(preg_match('/Run 1 Pending Migration\s*</', $page['body']) === 1, 'the Upgrade page lists ONE waiting upgrade and offers its button', 'HTTP ' . $page['status']);
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($page['body'])]);
brs_check(
    $pressed['status'] === 200 && $recordedAs(UPS_MIGRATION) === 1 && ups_setting('portal.installed_version') === $filesVersion
    && ups_setting('portal.schema_newest') === ups_newestIn($sqlDir),
    'pressing it runs the upgrade and records the version AND the newest upgrade file',
    'HTTP ' . $pressed['status'] . '; run: ' . $recordedAs(UPS_MIGRATION) . '; newest recorded: ' . ups_setting('portal.schema_newest')
);
$member = ups_request($jar['member'], 'GET', '/dashboard');
brs_check($member['status'] === 200, 'and a member then gets the dashboard (200)', 'HTTP ' . $member['status']);

echo "\nU8. Closed by the portal's own switch, nothing waiting\n";
ups_set('portal.maintenance.active', '1');
$dash = ups_request($jar['root'], 'GET', '/dashboard');
$home = ups_request($jar['root'], 'GET', '/');
ups_set('portal.maintenance.active', '0');
brs_check(
    $dash['status'] === 200 && str_contains($home['location'], 'admin/upgrade') === false && ups_isHoldingPage($home) === false,
    'a global administrator gets the dashboard, and neither "/" nor "/dashboard" sends them to the Upgrade page',
    "/ {$home['status']} {$home['location']}; /dashboard {$dash['status']} {$dash['location']}"
);

echo "\nU2. Versions equal and the newest upgrade file recorded\n";
Brs::$writer->query('RENAME TABLE tblMigrations TO tblZzUpsSetAside');
try {
    $before   = ups_counts();
    $stranger = ups_request('', 'GET', UPS_PAGE);
    $member   = ups_request($jar['member'], 'GET', '/dashboard');
    $after    = ups_counts();
    brs_check(
        $stranger['status'] === 302 && ups_isHoldingPage($stranger) === false && $member['status'] === 200 && $after === $before,
        'OPEN with the table of applied upgrades renamed away, and no question asked: the recorded newest file is what decides',
        "HTTP {$stranger['status']} and {$member['status']}; " . json_encode($before) . ' then ' . json_encode($after)
    );
    ups_setMark(null);
    $stranger = ups_request('', 'GET', UPS_PAGE);
    brs_check(ups_isHoldingPage($stranger) === true, 'CONTROL: take the record away and the same state is closed (it asks, and cannot tell)', 'HTTP ' . $stranger['status']);
} finally {
    Brs::$writer->query('DROP TABLE IF EXISTS tblMigrations');
    Brs::$writer->query('RENAME TABLE tblZzUpsSetAside TO tblMigrations');
    ups_setMark(ups_newestIn($sqlDir));
}

echo "\nU3. A newer upgrade file lands\n";
file_put_contents($sqlDir . '/' . UPS_NEWEST, "-- Written by tools/upgrade-pages-selftest.php for one run. Does nothing.\nSELECT 1;\n");
$stranger = ups_request('', 'GET', UPS_PAGE);
$line     = ups_healthLine($jar['root']);
unlink($sqlDir . '/' . UPS_NEWEST);
brs_check(
    ups_isHoldingPage($stranger) === true && str_contains($line, 'One database upgrade is waiting, so the portal is closed') === true,
    'CLOSED AT ONCE, with the versions equal: one upgrade is waiting',
    'HTTP ' . $stranger['status'] . '; ' . $line
);

echo "\nU4. A stale record, nothing waiting\n";
ups_setMark('000_selftest_an_older_copy.sql');
$before   = ups_counts();
$stranger = ups_request('', 'GET', UPS_PAGE);
brs_check(
    $stranger['status'] === 302 && ups_isHoldingPage($stranger) === false && ups_counts()['asks'] - $before['asks'] === 1,
    'open, and the request asked once whether an upgrade is waiting',
    'HTTP ' . $stranger['status'] . '; questions: ' . (ups_counts()['asks'] - $before['asks'])
);
$page   = ups_request($jar['root'], 'GET', '/admin/upgrade');
$notice = preg_match('/<p id="upgrade-notice">(.*?)<\/p>/s', $page['body'], $found) === 1 ? ups_text($found[1]) : '(no such sentence)';
brs_check(
    str_contains($page['body'], 'id="upgrade-finish"') === true
    && str_contains($notice, 'The database has not recorded the newest upgrade files on the server (the version number is the same, ' . $filesVersion . ', as happens with test copies). No database upgrade is waiting, so this does not close the portal.') === true,
    'the Upgrade page offers "Finish the upgrade" and says why',
    $notice
);
$signpost = ups_request($jar['root'], 'GET', '/admin/migrations');
brs_check(str_contains($signpost['body'], 'id="migrations-use-upgrade"') === true && str_contains($signpost['body'], 'name="run"') === false, 'Admin, Migrations points to the Upgrade page and offers nothing to run');
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($page['body'])]);
brs_check(
    $pressed['status'] === 200 && ups_setting('portal.schema_newest') === ups_newestIn($sqlDir),
    'pressing it records the newest upgrade file',
    'HTTP ' . $pressed['status'] . '; newest recorded: ' . ups_setting('portal.schema_newest')
);
$before = ups_counts();
ups_request('', 'GET', UPS_PAGE);
ups_request($jar['member'], 'GET', '/dashboard');
brs_check(ups_counts() === $before, 'and that stopped the asking: two more requests, no question');

echo "\nU5. The Settings page, and one organisation's own row of the record\n";
$markRows   = static fn (): array => Brs::$writer->query("SELECT settingID, siteID, settingValue FROM tblSettings WHERE settingKey = 'portal.schema_newest' ORDER BY settingID")->fetch_all(MYSQLI_ASSOC);
$rowsBefore = $markRows();
$rowId      = (int) ($rowsBefore[0]['settingID'] ?? 0);
$changed    = $sendToSettings('/settings/save', ['settingID' => (string) $rowId, 'settingKey' => 'portal.schema_newest', 'settingValue' => '999_typed.sql']);
brs_check($rowId > 0 && $refusedInWords($changed) === true && $markRows() === $rowsBefore, 'CHANGING the recorded newest file there is refused, for a global administrator too', 'HTTP ' . $changed['status'] . '; rows: ' . json_encode($markRows()));
$added         = $sendToSettings('/settings/save', ['settingID' => '0', 'settingKey' => 'portal.schema_newest', 'settingValue' => '999_typed.sql']);
$addedCapitals = $sendToSettings('/settings/save', ['settingID' => '0', 'settingKey' => 'Portal.Schema_Newest', 'settingValue' => '999_typed.sql']);
brs_check($refusedInWords($added) === true && $refusedInWords($addedCapitals) === true && $markRows() === $rowsBefore, 'ADDING it (also written with capitals) is refused in the same words', "HTTP {$added['status']} and {$addedCapitals['status']}; rows: " . json_encode($markRows()));
$deleted = $sendToSettings('/settings', ['action' => 'delete', 'settingID' => (string) $rowId]);
brs_check($refusedInWords($deleted) === true && $markRows() === $rowsBefore, 'DELETING it is refused in the same words', 'HTTP ' . $deleted['status'] . '; rows: ' . json_encode($markRows()));
// One organisation's own row, put there by hand and naming the file that has just landed.
Brs::$writer->query("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (1, 'portal.schema_newest', '" . UPS_NEWEST . "', '', 0)");
$orgRowId = (int) Brs::$writer->insert_id;
file_put_contents($sqlDir . '/' . UPS_NEWEST, "-- Written by tools/upgrade-pages-selftest.php for one run. Does nothing.\nSELECT 1;\n");
$stranger = ups_request('', 'GET', UPS_PAGE);
$member   = ups_request($jar['member'], 'GET', '/dashboard');
unlink($sqlDir . '/' . UPS_NEWEST);
brs_check(
    ups_isHoldingPage($stranger) === true && ups_isHoldingPage($member) === true,
    'ONE ORGANISATION\'S OWN ROW naming the newest file does not count: closed',
    "HTTP {$stranger['status']} and {$member['status']}"
);
$rowsWithOrg = $markRows();
$orgChanged  = $sendToSettings('/settings/save', ['settingID' => (string) $orgRowId, 'settingKey' => 'portal.schema_newest', 'settingValue' => '998_typed.sql']);
$orgDeleted  = $sendToSettings('/settings', ['action' => 'delete', 'settingID' => (string) $orgRowId]);
brs_check(
    count($rowsWithOrg) === 2 && $markRows() === $rowsWithOrg,
    'and that organisation\'s row is neither changed nor deleted through the Settings page',
    "HTTP {$orgChanged['status']} and {$orgDeleted['status']}; rows: " . json_encode($markRows())
);
Brs::$writer->query("DELETE FROM tblSettings WHERE settingKey = 'portal.schema_newest' AND siteID IS NOT NULL");

echo "\nA. The database is AHEAD of the files (#1192)\n";
$aheadRefusal = 'Nothing was run and nothing was recorded: the database is ahead of these files.';
$folders      = static fn (): array => glob($backups . '/*') ?: [];
/** Draw the Upgrade page, send its form anyway, and draw the page that answers. */
$pressAnyway = static function (array $post) use ($jar): array {
    $page  = ups_request($jar['root'], 'GET', '/admin/upgrade');
    // No form is drawn in this state, so the token is taken from the page's head.
    $token = preg_match('/name="csrf-token" content="([0-9a-f]{64})"/', $page['body'], $found) === 1 ? $found[1] : ups_token($page['body']);
    $sent  = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => $token] + $post);
    return ['before' => $page, 'sent' => $sent, 'after' => ups_request($jar['root'], 'GET', '/admin/upgrade')];
};
$box = static fn (string $html): string => preg_match('/<div class="alert alert-danger" id="upgrade-ahead">(.*?)<\/div>/s', $html, $found) === 1 ? ups_text($found[1]) : '(no such box)';
$versionWas = ups_setting('portal.installed_version');
$newestHere = ups_newestIn($sqlDir);
$aheadMark  = '999_from_a_newer_package.sql';
$deletedOld = '300_suggestion_cancelled_while_waiting.sql';
$runWas     = null;
try {
    foreach (['A1' => ['9.9.9', $newestHere], 'A2' => [$filesVersion, $aheadMark]] as $id => [$version, $mark]) {
        ups_set('portal.installed_version', $version);
        ups_setMark($mark);
        $foldersBefore = $folders();
        $stranger = ups_request('', 'GET', UPS_PAGE);
        $member   = ups_request($jar['member'], 'GET', '/dashboard');
        brs_check($stranger['status'] === 302 && ups_isHoldingPage($stranger) === false && $member['status'] === 200, $id . ': the portal is left open', "HTTP {$stranger['status']} and {$member['status']}");
        $finish   = $pressAnyway([]);
        $expected = 'The database is ahead of these files: it records version ' . $version . ' and upgrade file ' . $mark
            . ', and the files on the server are version ' . $filesVersion . ', newest upgrade file ' . $newestHere . '. A newer package was installed here before.';
        brs_check(str_contains($box($finish['before']['body']), $expected) === true && ups_offersAButton($finish['before']['body']) === false, $id . ': the Upgrade page says so, with both sides named, and offers neither button', $box($finish['before']['body']));
        brs_check($finish['sent']['status'] === 302 && str_contains(ups_text($finish['after']['body']), $aheadRefusal . ' See the box below.') === true, $id . ': "finish" sent anyway is refused in words', 'HTTP ' . $finish['sent']['status']);
        $run = $pressAnyway(['go_on_without_way_back' => '1']);
        brs_check($run['sent']['status'] === 302 && str_contains(ups_text($run['after']['body']), $aheadRefusal . ' See the box below.') === true, $id . ': "run, without a way back" sent anyway is refused in words', 'HTTP ' . $run['sent']['status']);
        brs_check(ups_setting('portal.installed_version') === $version, $id . ': the recorded version is unchanged', ups_setting('portal.installed_version'));
        brs_check(ups_setting('portal.schema_newest') === $mark, $id . ': the recorded newest file is unchanged', ups_setting('portal.schema_newest'));
        brs_check($folders() === $foldersBefore && ups_setting('portal.maintenance.active') !== '1', $id . ': no snapshot folder was made and the switch was not touched');
        brs_check(str_contains(ups_healthLine($jar['root']), 'The database is ahead of these files') === true, $id . ': the health page says it too', ups_healthLine($jar['root']));
    }

    // A3: still A2's state, and now something is "waiting" by name.
    $runWas = $newestHere;
    Brs::$writer->prepare('DELETE FROM tblMigrations WHERE filename = ?')->execute([$runWas]);
    $held = static fn (): int => $recordedAs($runWas);
    brs_check($held() === 0, 'A3: (set up) the newest file here is no longer recorded as applied');
    $foldersBefore = $folders();
    $run = $pressAnyway([]);
    brs_check(
        ups_offersAButton($run['before']['body']) === false && $run['sent']['status'] === 302 && str_contains(ups_text($run['after']['body']), $aheadRefusal) === true,
        'A3: with a file waiting by name, the Upgrade page offers nothing and "run" sent anyway is refused', 'HTTP ' . $run['sent']['status']
    );
    brs_check($held() === 0 && $folders() === $foldersBefore, 'A3: nothing ran: the file is still not recorded, and no snapshot was taken');
    $migrations = ups_request($jar['root'], 'GET', '/admin/migrations');
    brs_check(str_contains($migrations['body'], 'id="migrations-database-ahead"') === true && str_contains($migrations['body'], 'name="run"') === false, 'A3: Admin, Migrations says so and offers nothing to run');
    foreach ([['run' => 'all'], ['run' => 'single', 'filename' => $runWas]] as $post) {
        $token = preg_match('/name="csrf-token" content="([0-9a-f]{64})"/', $migrations['body'], $found) === 1 ? $found[1] : '';
        $sent  = ups_request($jar['root'], 'POST', '/admin/migrations', ['csrf_token' => $token] + $post);
        brs_check(str_contains(ups_text($sent['body']), $aheadRefusal) === true && $held() === 0, 'A3: a run sent to Admin, Migrations (' . $post['run'] . ') is refused, and nothing ran', 'HTTP ' . $sent['status']);
    }
    Brs::$writer->prepare('INSERT IGNORE INTO tblMigrations (filename) VALUES (?)')->execute([$runWas]);
    $runWas = null;

    // A4: not ahead.
    ups_set('portal.installed_version', $filesVersion);
    ups_setMark($newestHere);
    Brs::$writer->prepare('INSERT IGNORE INTO tblMigrations (filename) VALUES (?)')->execute([$deletedOld]);
    $stranger = ups_request('', 'GET', UPS_PAGE);
    $page     = ups_request($jar['root'], 'GET', '/admin/upgrade');
    brs_check(
        $stranger['status'] === 302 && ups_isHoldingPage($stranger) === false && $box($page['body']) === '(no such box)',
        'A4: NOT ahead because the database holds the name of a file that was since deleted (' . $deletedOld . '): open, and no warning', 'HTTP ' . $stranger['status'] . '; ' . $box($page['body'])
    );
    ups_setMark('290_x.sql');
    $page = ups_request($jar['root'], 'GET', '/admin/upgrade');
    brs_check(str_contains($page['body'], 'id="upgrade-finish"') === true && $box($page['body']) === '(no such box)', 'A4: a LOWER recorded number is stale, not ahead: "Finish the upgrade" is offered');
    $pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($page['body'])]);
    brs_check($pressed['status'] === 200 && ups_setting('portal.schema_newest') === $newestHere, 'A4: and pressing it records, as before', 'HTTP ' . $pressed['status'] . '; ' . ups_setting('portal.schema_newest'));

    // A6: the page's own refusal cannot help when the newer record lands after
    // the request began. The press writes a SecretSettingsRepaired line just
    // before it records, so a trigger on that line is that moment.
    ups_setMark('290_x.sql');
    $page = ups_request($jar['root'], 'GET', '/admin/upgrade');
    Brs::$writer->query('DROP TRIGGER IF EXISTS `trgZzUpsAhead`');
    Brs::$writer->query(
        "CREATE TRIGGER `trgZzUpsAhead` AFTER INSERT ON `tblActivityLogs` FOR EACH ROW "
        . "UPDATE `tblSettings` SET `settingValue` = '" . $aheadMark . "' "
        . "WHERE `settingKey` = 'portal.schema_newest' AND `siteID` IS NULL AND NEW.`activityType` = 'SecretSettingsRepaired'"
    );
    try {
        $pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($page['body'])]);
    } finally {
        Brs::$writer->query('DROP TRIGGER IF EXISTS `trgZzUpsAhead`');
    }
    brs_check(
        $pressed['status'] === 200 && ups_setting('portal.schema_newest') === $aheadMark && str_contains($pressed['body'], 'id="upgrade-version-recorded"') === false,
        'A6: a newer record that lands DURING the press is not overwritten: recordVersion() reads again and writes nothing', 'HTTP ' . $pressed['status'] . '; recorded: ' . ups_setting('portal.schema_newest')
    );
} finally {
    if ($runWas !== null) {
        Brs::$writer->prepare('INSERT IGNORE INTO tblMigrations (filename) VALUES (?)')->execute([$runWas]);
    }
    Brs::$writer->prepare('DELETE FROM tblMigrations WHERE filename = ?')->execute([$deletedOld]);
    ups_set('portal.installed_version', $versionWas);
    ups_set('portal.maintenance.active', '0');
    ups_setMark($newestHere);
}

require_once $webSource . '/_core/SchemaAhead.php';
$cases = [
    'higher version'                    => ['9.9.9', '', '1.2.3', '292_a.sql'],
    'higher version, lower mark'        => ['9.9.9', '100_a.sql', '1.2.3', '292_a.sql'],
    'higher version, same mark number'  => ['9.9.9', '292_b.sql', '1.2.3', '292_a.sql'],
    'lower version'                     => ['1.0.0', '', '1.2.3', '292_a.sql'],
    'higher mark number'                => ['1.2.3', '293_b.sql', '1.2.3', '292_a.sql'],
    'same number, another name'         => ['1.2.3', '292_b.sql', '1.2.3', '292_a.sql'],
    'renamed upward (290 recorded)'     => ['1.2.3', '290_a.sql', '1.2.3', '292_a.sql'],
    'nothing recorded'                  => ['', '', '1.2.3', '292_a.sql'],
    'no files version, no folder'       => ['9.9.9', '999_b.sql', '', null],
    'folder cannot be listed'           => ['1.2.3', '999_b.sql', '1.2.3', null],
    'a mark with no number'             => ['1.2.3', 'typed', '1.2.3', '292_a.sql'],
    'four digits against three'         => ['1.2.3', '1000_b.sql', '1.2.3', '999_a.sql'],
    'three digits against four'         => ['1.2.3', '999_b.sql', '1.2.3', '1000_a.sql'],
];
$answers = array_map(static fn (array $c): bool => \Portal\Core\SchemaAhead::isAhead(...$c), $cases);
$wanted  = [
    'higher version' => true, 'higher version, lower mark' => false, 'higher version, same mark number' => true, 'lower version' => false,
    'higher mark number' => true, 'same number, another name' => false, 'renamed upward (290 recorded)' => false,
    'nothing recorded' => false, 'no files version, no folder' => false, 'folder cannot be listed' => false,
    'a mark with no number' => false, 'four digits against three' => true, 'three digits against four' => false,
];
brs_check($answers === $wanted, 'A5: SchemaAhead::isAhead() answers all ' . count($wanted) . ' cases as listed', json_encode($answers));

$errors = trim((string) @file_get_contents($child . '/php-errors.log'));
brs_check($errors === '', 'PHP\'s own error log is empty after all of that', substr($errors, 0, 600));

// =============================================================================
// 🗣️ THE HOLDING PAGE SAYS WHICH OF THE TWO REASONS IT IS CLOSED FOR (#583,
//    item f, 3 November 2026)
// =============================================================================
// `Maintenance::isActive()` answers true for TWO different reasons — an
// explicit flag an administrator (or the installer) set, or a database upgrade
// waiting — and the page said "is being upgraded" in BOTH. A visitor told the
// portal is being upgraded when an administrator has simply closed it is told
// something untrue, and the sentence promised an ending the portal cannot know.
//
// 🪤 NOTHING TESTED THE WORDING AT ALL before this, which is why it could be
//    wrong for however long it was: the checks above prove the page APPEARS
//    (503 and the heading) and that one withdrawn sentence is gone. "It appears"
//    and "it says something true" are different questions, and only the first
//    had an answer.
//
// Both branches are exercised, because a check that only ever sees one branch
// cannot tell the two sentences apart — this repository's commonest defect.
$upgradeWords = 'needs an administrator to finish it';
$flagWords    = 'closed at the moment';

// 🪤 THE UPGRADE BRANCH IS CHECKED EARLIER, not here, and the reason is worth
//    keeping: by this point every migration is recorded, so nothing is waiting
//    and `Maintenance::isActive()` correctly answers FALSE — the portal is
//    OPEN and a request for this page answers 302. My first version checked
//    both branches here and the upgrade one failed with "HTTP 302", which is
//    the "a fixture in which the branch cannot be taken tests nothing" lesson.
//    Winding the recorded version back is not enough either: being behind is
//    not the same as having something WAITING, which is exactly the #499
//    distinction the portal is built on.
//
// So the only reason left here is the flag, which is what makes this half
// unambiguous: if both reasons were true at once the check could not tell which
// sentence the page had chosen.
ups_set('portal.maintenance.active', '1');
$byFlag = ups_request('', 'GET', UPS_PAGE);
ups_set('portal.maintenance.active', '0');

brs_check(
    ups_isHoldingPage($byFlag) === true
    && str_contains($byFlag['body'], $flagWords) === true
    && str_contains($byFlag['body'], $upgradeWords) === false
    && str_contains($byFlag['body'], 'switch the portal back on') === true,
    'CLOSED BY THE FLAG: the page says an administrator switched it off, and does NOT claim an upgrade',
    'HTTP ' . $byFlag['status'] . '; says-upgrade=' . (str_contains($byFlag['body'], $upgradeWords) ? 'yes' : 'no')
);



echo "\nV. The portal finishes an upgrade by itself (#1248)\n";
// A package's own list of files, made for the scratch copy exactly as
// tools/package/build.sh makes it. One extra file is listed that nothing uses,
// so the test can take it away (half an upload) without breaking a page.
$manifestPath = $child . '/web/_core/package-files.sha256';
$extraPath    = $child . '/web/_core/zz-upgrade-pages-selftest.txt';
$writeManifest = static function () use ($child, $manifestPath, $filesVersion): void {
    $lines = [];
    $walk  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child . '/web', FilesystemIterator::SKIP_DOTS));
    foreach ($walk as $path => $info) {
        $relative = substr((string) $path, strlen($child . '/web') + 1);
        if ($info->isFile() === false || in_array(explode('/', $relative)[0], ['_auth_keys', '_uploads', '_backups', '_libraries'], true) === true
            || basename($relative) === '.htaccess' || $relative === '_core/package-files.sha256'
        ) {
            continue;
        }
        $lines[] = hash_file('sha256', (string) $path) . '  ' . $relative;
    }
    file_put_contents($manifestPath, '# version ' . $filesVersion . "\n" . implode("\n", $lines) . "\n# end " . count($lines) . "\n");
};
$go = static function (bool $header = true, string $jar = ''): array {
    $handle = ups_handle($jar, 'POST', '/upgrade/continue', []);
    if ($header === true) {
        curl_setopt($handle, CURLOPT_HTTPHEADER, ['Expect:', 'X-Portal-Upgrade: 1']);
    }
    return ups_answer($handle, curl_exec($handle));
};
$said   = static fn (array $answer): string => (string) (json_decode(trim($answer['body']), true)['status'] ?? '');
$state  = static function (): array {
    $row = Brs::$writer->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'portal.upgrade.auto_state' AND siteID IS NULL")->fetch_row();
    return $row === null ? [] : (array) json_decode((string) $row[0], true);
};
$forget = static function (): void {
    Brs::$writer->query("DELETE FROM tblSettings WHERE settingKey = 'portal.upgrade.auto_state'");
};
$ranFile = static fn (string $file): int => (int) Brs::$writer->query("SELECT COUNT(*) FROM tblMigrations WHERE filename = '" . $file . "'")->fetch_row()[0];
$copies  = static fn (): int => count(glob($backups . '/upgrade-*', GLOB_ONLYDIR) ?: []);
$screenOf = static function (string $html): string {
    return preg_match('/id="upgrade-simple" data-screen="([a-z]+)"/', $html, $m) === 1 ? $m[1] : '';
};

foreach ([UPS_MIGRATION, UPS_FAILS, UPS_PHANTOM, UPS_WAITS, UPS_SELF, UPS_EQUAL, UPS_NEWEST] as $left) {
    if (is_file($sqlDir . '/' . $left) === true) {
        unlink($sqlDir . '/' . $left);
    }
    Brs::$writer->query("DELETE FROM tblMigrations WHERE filename = '" . $left . "'");
}
ups_set('portal.maintenance.active', '0');
ups_set('portal.maintenance.message', '');
$forget();
file_put_contents($sqlDir . '/' . UPS_AUTO, "-- Written by tools/upgrade-pages-selftest.php for one run. Does nothing.\nSELECT 1;\n");
file_put_contents($extraPath, "listed, and used by nothing\n");
$writeManifest();
ups_setMark(ups_newestIn($webSource . '/_sql'));
ups_setBehind();

$before   = ups_counts();
$visits   = [ups_request('', 'GET', UPS_PAGE), ups_request($jar['member'], 'GET', '/dashboard'), ups_request('', 'GET', UPS_PAGE)];
$holding  = $visits[0]['body'];
brs_check(
    array_column($visits, 'status') === [503, 503, 503]
    && str_contains($holding, 'Updating to version ' . $filesVersion) === true
    && str_contains($holding, 'This usually takes a minute or two. This page will refresh by itself.') === true
    && str_contains($holding, 'X-Portal-Upgrade') === true,
    'a complete package with a database change waiting: the holding page says "Updating to version X" and carries the script that asks for the upgrade',
    'HTTP ' . implode(', ', array_column($visits, 'status'))
);
brs_check(
    $ranFile(UPS_AUTO) === 0 && ups_setting('portal.installed_version') === UPS_OLD && $state() === [] && ups_counts()['records'] === $before['records'],
    'AN ORDINARY REQUEST RECORDS NOTHING: opening pages ran no database change, recorded no version and started no attempt'
);
$plain = $go(false);
brs_check($said($plain) === '' && $ranFile(UPS_AUTO) === 0 && $state() === [], 'and a POST without the script\'s own header starts nothing either', 'HTTP ' . $plain['status']);

rename($extraPath, $extraPath . '.away');
$answer = $go();
brs_check(
    $said($answer) === 'waiting' && $ranFile(UPS_AUTO) === 0 && ups_setting('portal.installed_version') === UPS_OLD && ($state()['outcome'] ?? '') === 'files',
    'AN INCOMPLETE UPLOAD RECORDS NOTHING: one listed file missing, so the answer is "waiting", and no change ran and no version was recorded',
    'answer: ' . trim($answer['body']) . '; state: ' . json_encode($state())
);
$adminPage = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check($screenOf($adminPage['body']) === 'files', 'and the Upgrade page shows a global administrator "Waiting for the new files"', 'screen: ' . $screenOf($adminPage['body']));
file_put_contents($extraPath, "a different file of the same name, half written\n");
$forget();
$answer = $go();
brs_check(
    $said($answer) === 'waiting' && $ranFile(UPS_AUTO) === 0 && ups_setting('portal.installed_version') === UPS_OLD && ($state()['count'] ?? 0) === 1,
    'a listed file that is there but is NOT the listed file yet counts the same as a missing one',
    'answer: ' . trim($answer['body']) . '; state: ' . json_encode($state())
);
brs_check(
    str_contains($adminPage['body'], '_core/zz-upgrade-pages-selftest.txt') === true && str_contains($adminPage['body'], 'Finish update anyway') === false,
    'the missing file is named, and because it is part of the portal\'s own code there is no way to finish anyway'
);
rename($extraPath . '.away', $extraPath);
$picture = $child . '/web/public_html/assets/images/logo.svg';
rename($picture, $picture . '.away');
$forget();
$go();
$waiting = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(
    str_contains($waiting['body'], 'public_html/assets/images/logo.svg') === true && str_contains($waiting['body'], 'Finish update anyway') === true,
    'a missing file that is neither a database change nor the portal\'s own code is named, with a way to finish anyway'
);
rename($picture . '.away', $picture);

// A list cut off at a line end (#1282): the last file line and the end line are
// gone, so what is left looks like a complete list of fewer files.
$cut = explode("\n", rtrim((string) file_get_contents($manifestPath), "\n"));
array_splice($cut, -2);
file_put_contents($manifestPath, implode("\n", $cut) . "\n");
$forget();
$answer = $go();
brs_check(
    $said($answer) === 'waiting' && $ranFile(UPS_AUTO) === 0 && ups_setting('portal.installed_version') === UPS_OLD,
    'A LIST CUT OFF AT A LINE END is not taken for a whole one: "waiting", nothing run, no version recorded',
    'answer: ' . trim($answer['body']) . '; state: ' . json_encode($state())
);
$writeManifest();
$forget();

// Looking again slows down when nothing has changed for a long while (#1282).
rename($extraPath, $extraPath . '.away');
$slowTarget = $filesVersion . '|' . ups_newestIn($sqlDir);
// Older than the looks recorded below, so "written since" means something.
sleep(13);
$waitingFor = static function (int $since, int $ago = 12) use ($slowTarget, $forget): int {
    $forget();
    $checked = time() - $ago;
    Brs::$writer->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue) VALUES (NULL, 'portal.upgrade.auto_state', ?)")
        ->execute([json_encode(['target' => $slowTarget, 'outcome' => 'files', 'attempts' => 0, 'count' => 1, 'since' => $since, 'checked' => $checked])]);
    return $checked;
};
$checked = $waitingFor(time() - 3600);
$answer  = $go();
brs_check(
    $said($answer) === 'waiting' && ($state()['checked'] ?? 0) === $checked,
    'NOTHING HAS CHANGED FOR AN HOUR: moments after the last look the files are not read again',
    'answer: ' . trim($answer['body']) . '; checked was ' . $checked . '; state: ' . json_encode($state())
);
$checked = $waitingFor(time() - 3600);
touch($manifestPath);
$answer = $go();
brs_check(
    $said($answer) === 'waiting' && ($state()['checked'] ?? 0) > $checked,
    'BUT A FILE WRITTEN SINCE THE LAST LOOK is read at once, however long it had been still',
    'answer: ' . trim($answer['body']) . '; checked was ' . $checked . '; state: ' . json_encode($state())
);
$since   = time() - 60;
$checked = $waitingFor($since);
$answer  = $go();
brs_check(
    $said($answer) === 'waiting' && ($state()['checked'] ?? 0) > $checked && ($state()['since'] ?? 0) === $since,
    'and while the upload is fresh they are, keeping the moment the count last changed',
    'answer: ' . trim($answer['body']) . '; checked was ' . $checked . '; state: ' . json_encode($state())
);
// While files are arriving, one is always newer than the last look: that alone
// must not have them all read again straight away (#1282).
$checked = $waitingFor(time() - 60, 3);
touch($manifestPath);
$answer = $go();
brs_check(
    $said($answer) === 'waiting' && ($state()['checked'] ?? 0) === $checked,
    'BUT NOT BACK TO BACK: a file written seconds after the last look does not have the files read again at once',
    'answer: ' . trim($answer['body']) . '; checked was ' . $checked . '; state: ' . json_encode($state())
);
rename($extraPath . '.away', $extraPath);
$forget();
rename($sqlDir . '/' . UPS_AUTO, $sqlDir . '/' . UPS_AUTO . '.away');
$forget();
$go();
$waiting = ups_request($jar['root'], 'GET', '/admin/upgrade');
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($waiting['body'])]);
$after   = ups_text(ups_request($jar['root'], 'GET', '/admin/upgrade')['body']);
brs_check(
    str_contains($waiting['body'], '_sql/' . UPS_AUTO) === true && str_contains($waiting['body'], 'Finish update anyway') === false
    && ups_setting('portal.installed_version') === UPS_OLD && str_contains($pressed['body'] . $after, 'have not finished uploading') === true,
    'A DATABASE CHANGE STILL MISSING: it is named, there is no way to finish anyway, and a press sent regardless runs and records nothing',
    'HTTP ' . $pressed['status']
);
rename($sqlDir . '/' . UPS_AUTO . '.away', $sqlDir . '/' . UPS_AUTO);
$forget();

// A list that is itself bad refuses a press (#1282): it cannot say what is missing.
$whole = (string) file_get_contents($manifestPath);
foreach ([
    'cut in the middle of a line' => substr($whole, 0, -40),
    'for another version'         => (string) preg_replace('/^# version \S+/', '# version 0.0.2', $whole),
] as $how => $bad) {
    file_put_contents($manifestPath, $bad);
    $formToken = ups_token(ups_request($jar['root'], 'GET', '/admin/upgrade')['body']);
    $pressed   = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => $formToken]);
    $after     = ups_text(ups_request($jar['root'], 'GET', '/admin/upgrade')['body']);
    brs_check(
        $ranFile(UPS_AUTO) === 0 && ups_setting('portal.installed_version') === UPS_OLD
        && str_contains(ups_text($pressed['body']) . $after, 'is not complete or belongs to another version') === true,
        'A LIST ' . strtoupper($how) . ': a press runs and records nothing, and says why',
        'HTTP ' . $pressed['status'] . '; recorded: ' . ups_setting('portal.installed_version')
    );
    // Put everything back, whatever happened.
    $writeManifest();
    Brs::$writer->query("DELETE FROM tblMigrations WHERE filename = '" . UPS_AUTO . "'");
    ups_setBehind();
    ups_set('portal.maintenance.active', '0');
    ups_set('portal.maintenance.message', '');
    $forget();
}

$holder = brs_connect();
$holder->query("SELECT GET_LOCK(CONCAT('portal-upgrade-', LEFT(SHA2(DATABASE(), 256), 40)), 0)");
$answer = $go();
brs_check(
    $said($answer) === 'working' && $ranFile(UPS_AUTO) === 0 && ups_setting('portal.installed_version') === UPS_OLD && $state() === [],
    'ONE AT A TIME: while another connection holds the upgrade lock, a second run is told "working" and does nothing',
    'answer: ' . trim($answer['body'])
);
$formToken = ups_token(ups_request($jar['root'], 'GET', '/admin/upgrade')['body']);
$pressed   = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => $formToken]);
$after     = ups_text(ups_request($jar['root'], 'GET', '/admin/upgrade')['body']);
brs_check(
    $ranFile(UPS_AUTO) === 0 && ups_setting('portal.installed_version') === UPS_OLD && str_contains($pressed['body'] . $after, 'An update is already running') === true,
    'and so is the button on the Upgrade page',
    'HTTP ' . $pressed['status']
);
$holder->query('SELECT RELEASE_ALL_LOCKS()');
$holder->close();

// Each check from here to the logo's starts with the same change still to run.
$pendingAgain = static function () use ($webSource, $forget): void {
    Brs::$writer->query("DELETE FROM tblMigrations WHERE filename IN ('" . UPS_AUTO . "', '" . UPS_UNLISTED . "')");
    ups_setBehind();
    ups_setMark(ups_newestIn($webSource . '/_sql'));
    ups_set('portal.maintenance.active', '0');
    ups_set('portal.maintenance.message', '');
    $forget();
};

// A package of the SAME version, uploaded `_sql` folder first: the new change is
// there and the new list is not (#1282). The portal must not stay stuck.
file_put_contents($sqlDir . '/' . UPS_UNLISTED, "-- Written by tools/upgrade-pages-selftest.php for one run. Does nothing.\nSELECT 1;\n");
$copiesBefore = $copies();
$answers      = [$said($go()), $said($go())];
brs_check(
    $answers === ['admin', 'admin'] && ($state()['outcome'] ?? '') === 'failed' && $copies() === $copiesBefore && $ranFile(UPS_AUTO) === 0,
    'A CHANGE THE LIST DOES NOT NAME: nothing is run and no safety copy is taken, and asking again changes nothing',
    'answers: ' . implode(', ', $answers) . '; state: ' . json_encode($state())
);
$writeManifest();
$answer = $go();
brs_check(
    $said($answer) === 'done' && $ranFile(UPS_UNLISTED) === 1 && ups_setting('portal.installed_version') === $filesVersion,
    'AND WHEN THE NEW LIST ARRIVES the portal upgrades itself, with nobody pressing "Try again"',
    'answer: ' . trim($answer['body']) . '; state: ' . json_encode($state())
);
unlink($sqlDir . '/' . UPS_UNLISTED);
$writeManifest();
$pendingAgain();

// The session cookie of the member's browser, and the file the server keeps that session in.
$sessionOf = static function (string $jarFile) use ($child): array {
    foreach (file($jarFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $parts = explode("\t", $line);
        if (count($parts) === 7 && preg_match('/^[A-Za-z0-9,-]+$/', $parts[6]) === 1 && is_file($child . '/sessions/sess_' . $parts[6]) === true) {
            return [$parts[5], $child . '/sessions/sess_' . $parts[6]];
        }
    }
    ups_refuse('The member\'s session file was not found.');
};
// Change one of the portal's own files in the scratch copy, for one check.
$classPath = $child . '/web/_core/PackageFiles.php';
$classWas  = (string) file_get_contents($classPath);
$plant     = static function (string $find, string $instead) use ($classPath, $classWas, $writeManifest): void {
    $planted = str_replace($find, $instead, $classWas, $hits);
    if ($hits !== 1) {
        ups_refuse('PackageFiles.php no longer holds the line this test changes: ' . $find);
    }
    file_put_contents($classPath, $planted);
    $writeManifest();
};

// The last file arriving WHILE the files are being read (#1282). A pause is put
// after the reading, so that the file can be put back inside it.
$hashed = $child . '/the-files-have-been-read';
$plant('return count(self::notReady($files));', '$n = count(self::notReady($files)); touch(' . var_export($hashed, true) . '); sleep(3); return $n;');
rename($extraPath, $extraPath . '.away');
[, $sessionFile] = $sessionOf($jar['member']);
sleep(2);   // so that only the file put back below counts as written since the look
$handle = ups_handle($jar['member'], 'POST', '/upgrade/continue', []);
curl_setopt($handle, CURLOPT_HTTPHEADER, ['Expect:', 'X-Portal-Upgrade: 1']);
$multi = curl_multi_init();
curl_multi_add_handle($multi, $handle);
$running = 0;
$until   = time() + 120;
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 0.1);
    clearstatcache(true, $hashed);
} while ($running > 0 && is_file($hashed) === false && time() < $until);
$inThePause = $running > 0 && is_file($hashed) === true;
rename($extraPath . '.away', $extraPath);
$held     = fopen($sessionFile, 'r+');
$wasFree  = flock($held, LOCK_EX | LOCK_NB);
flock($held, LOCK_UN);
fclose($held);
while ($running > 0 && time() < $until) {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 0.1);
}
$first = ups_answer($handle, (string) curl_multi_getcontent($handle));
curl_multi_remove_handle($multi, $handle);
curl_multi_close($multi);
brs_check(
    $inThePause === true && $wasFree === true,
    'WHILE THE FILES ARE BEING READ the member\'s session is not held, so their other clicks do not wait',
    'in the pause: ' . ($inThePause ? 'yes' : 'no') . '; session free: ' . ($wasFree ? 'yes' : 'no')
);
$late = $state();
if (($late['outcome'] ?? '') === 'files') {
    // As if nothing had changed for an hour, so that only the late file can have them read again soon.
    Brs::$writer->prepare("UPDATE tblSettings SET settingValue = ? WHERE settingKey = 'portal.upgrade.auto_state' AND siteID IS NULL")
        ->execute([json_encode(array_replace($late, ['since' => time() - 3600]))]);
}
sleep(11);
$answer = $go();
brs_check(
    $said($first) === 'waiting' && ($late['count'] ?? 0) === 1 && $said($answer) === 'done' && $ranFile(UPS_AUTO) === 1,
    'A FILE THAT ARRIVED WHILE THE FILES WERE BEING READ is seen at the next look, not minutes later',
    'first: ' . trim($first['body']) . '; then: ' . trim($answer['body']) . '; state: ' . json_encode($state())
);
file_put_contents($classPath, $classWas);
$writeManifest();
$pendingAgain();

// An error part-way must not reach the error page, which would start a new
// session and so sign the member out (#1282).
$plant('foreach ($waiting as $name) {', 'throw new \RuntimeException(\'planted by the self-test\'); foreach ($waiting as $name) {');
[$cookieName] = $sessionOf($jar['member']);
$handle = ups_handle($jar['member'], 'POST', '/upgrade/continue', []);
curl_setopt($handle, CURLOPT_HTTPHEADER, ['Expect:', 'X-Portal-Upgrade: 1']);
$raw    = curl_exec($handle);
$answer = ups_answer($handle, $raw);
$newCookie = preg_match('/^Set-Cookie:\s*' . preg_quote($cookieName, '/') . '=/mi', substr((string) $raw, 0, (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE))) === 1;
brs_check(
    $said($answer) === 'waiting' && $newCookie === false && $ranFile(UPS_AUTO) === 0,
    'AN ERROR PART-WAY is answered "waiting", and the member is given no new session',
    'HTTP ' . $answer['status'] . '; ' . substr(trim($answer['body']), 0, 80) . '; new session cookie: ' . ($newCookie ? 'yes' : 'no')
);
file_put_contents($classPath, $classWas);
$writeManifest();
$answer = $go();
$page   = ups_request($jar['member'], 'GET', '/dashboard');
brs_check(
    $said($answer) === 'done' && $page['status'] === 200,
    'and once the fault is gone the upgrade finishes, with the member still signed in',
    'answer: ' . trim($answer['body']) . '; /dashboard HTTP ' . $page['status']
);
$pendingAgain();
// Only the newest ten safety copies are kept, so the counts below would stand
// still with the ones taken above.
foreach (glob($backups . '/upgrade-*', GLOB_ONLYDIR) ?: [] as $made) {
    array_map('unlink', glob($made . '/{,.}[!.]*', GLOB_BRACE) ?: []);
    rmdir($made);
}

// A logo that cannot be copied into the safety copy must not stop the upgrade
// (#1282). Root reads a mode 0000 file, so this cannot be shown as root.
if (function_exists('posix_geteuid') === true && posix_geteuid() === 0) {
    ups_refuse('This test cannot run as root: it needs a file it is not allowed to read.');
}
$logoDir = $child . '/web/_uploads/brand';
if (is_dir($logoDir) === false) {
    mkdir($logoDir, 0700, true);
}
$logo = $logoDir . '/' . str_repeat('a', 32) . '.png';
file_put_contents($logo, 'not readable');
chmod($logo, 0000);
$copiesBefore  = $copies();
$secretsBefore = ups_lines('SecretSettingsRepaired');
$answer = $go(true, $jar['member']);
chmod($logo, 0600);
unlink($logo);
$lines  = ups_recordedLines();
brs_check(
    $said($answer) === 'done' && $ranFile(UPS_AUTO) === 1 && ups_setting('portal.installed_version') === $filesVersion,
    'A COMPLETE UPLOAD UPGRADES ITSELF: one request from nobody in particular ran the waiting change and recorded the version',
    'answer: ' . trim($answer['body']) . '; state: ' . json_encode($state()) . '; recorded: ' . ups_setting('portal.installed_version')
);
brs_check($copies() === $copiesBefore + 1, 'it saved a safety copy of the database first', 'copies: ' . $copiesBefore . ' then ' . $copies());
brs_check(ups_lines('UpgradeSnapshotWithoutLogos') === 1, 'A LOGO THE COPY COULD NOT TAKE did not stop the upgrade, and the activity log says the copy lacks it');
$whose = Brs::$writer->query(
    "SELECT activityType, userID, sessionID FROM tblActivityLogs WHERE logID > " . (int) $ups['logMark']
    . " AND activityType IN ('PortalVersionRecorded', 'SecretSettingsRepaired') ORDER BY logID DESC LIMIT 2"
)->fetch_all(MYSQLI_ASSOC);
brs_check(
    count($whose) === 2 && array_filter($whose, static fn (array $r): bool => $r['userID'] !== null || $r['sessionID'] !== null) === [],
    'A SIGNED-IN MEMBER whose browser asked is not named: the upgrade\'s records have no account and no session', json_encode($whose)
);
$continueBody = (string) strstr((string) strstr(php_strip_whitespace($child . '/web/_core/AutoUpgrade.php'), 'function continueRun('), 'function takeSuccessMessage(', true);
$letGoAt      = strpos($continueBody, 'letGoOfSession(');
$readAt       = strpos($continueBody, 'PackageFiles::read(');
brs_check($letGoAt !== false && $readAt !== false && $letGoAt < $readAt, 'the session is let go of before the list of files is read, so other clicks do not wait');
brs_check(count($lines) === 1 && str_contains((string) ($lines[0] ?? ''), 'by the portal itself') === true, 'and the activity log says the portal recorded the version itself', brs_say($lines));
brs_check(
    ups_isHoldingPage(ups_request('', 'GET', UPS_PAGE)) === false && ups_request($jar['member'], 'GET', '/dashboard')['status'] === 200,
    'and the portal is open again, to a stranger and to a member'
);
$first  = ups_request($jar['root'], 'GET', '/admin/upgrade');
$second = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(
    preg_match('/id="upgrade-done-by-itself"/', $first['body']) === 1 && str_contains($first['body'], 'Updated to version ' . $filesVersion . ' at ') === true
    && str_contains($second['body'], 'id="upgrade-done-by-itself"') === false,
    'the Upgrade page says "Updated to version X at HH:MM" once, and not the next time'
);
brs_check(
    str_contains($first['body'], 'Stored secrets') === false && ups_lines('SecretSettingsRepaired') === $secretsBefore + 1,
    'after an automatic run there is no "Stored secrets" card: the facts are in the activity log (what INSTALL.md step 12 says)',
    'records: ' . $secretsBefore . ' then ' . ups_lines('SecretSettingsRepaired')
);
brs_check($said($go()) === 'done', 'asking again when nothing is owed answers "done"');

// A safety copy that cannot be restored whole, with nobody there to choose (#1282).
$loose = brs_connect();
$loose->query("SET SESSION sql_mode = ''");
$loose->query("CREATE TABLE tblZzUpsUnlisted (id INT PRIMARY KEY, word ENUM('a'))");
$loose->query("INSERT INTO tblZzUpsUnlisted (id, word) VALUES (1, 'not on the list')");
$loose->close();
Brs::$writer->query("DELETE FROM tblMigrations WHERE filename = '" . UPS_AUTO . "'");
ups_setBehind();
$forget();
$answer    = $go();
$adminPage = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(
    $said($answer) === 'admin' && str_contains(ups_text($adminPage['body']), 'a second button for that then appears') === true
    && str_contains(ups_text($adminPage['body']), 'use the second button below') === false,
    'NO WAY BACK, FOUND WITH NOBODY THERE: the page\'s words point at the button that is really on it',
    'answer: ' . trim($answer['body']) . '; screen: ' . $screenOf($adminPage['body'])
);
$pressed = ups_request($jar['root'], 'POST', '/admin/upgrade', ['csrf_token' => ups_token($adminPage['body'])]);
$next    = $pressed['status'] === 302 ? ups_request($jar['root'], 'GET', '/admin/upgrade') : $pressed;
brs_check(str_contains($next['body'], 'id="upgrade-go-on-anyway"') === true && $ranFile(UPS_AUTO) === 0, 'and "Try again" leads to that second button', 'HTTP ' . $pressed['status']);
Brs::$writer->query('DROP TABLE tblZzUpsUnlisted');
Brs::$writer->query("INSERT IGNORE INTO tblMigrations (filename) VALUES ('" . UPS_AUTO . "')");
ups_set('portal.installed_version', $filesVersion);
ups_set('portal.maintenance.active', '0');
ups_set('portal.maintenance.message', '');
$forget();

// Two attempts that started and never finished.
file_put_contents($sqlDir . '/' . UPS_AUTO2, "-- Written by tools/upgrade-pages-selftest.php for one run. Fails on purpose.\nSELECT 1 FROM `" . UPS_NO_TABLE . "`;\n");
$writeManifest();
ups_setMark(ups_newestIn($webSource . '/_sql'));
ups_setBehind();
$target = $filesVersion . '|' . ups_newestIn($sqlDir);
$forget();
$abandoned = json_encode(['target' => $target, 'outcome' => 'running', 'attempts' => 2, 'started' => time() - 3600]);
Brs::$writer->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue) VALUES (NULL, 'portal.upgrade.auto_state', ?)")->execute([$abandoned]);
$answer = $go();
brs_check(
    $said($answer) === 'admin' && $ranFile(UPS_AUTO2) === 0 && ups_setting('portal.installed_version') === UPS_OLD,
    'TWO ABANDONED ATTEMPTS: it is not started a third time',
    'answer: ' . trim($answer['body']) . '; state: ' . json_encode($state())
);
$adminPage = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(
    $screenOf($adminPage['body']) === 'button' && str_contains($adminPage['body'], 'started the update twice') === true,
    'the Upgrade page shows the button, with the reason',
    'screen: ' . $screenOf($adminPage['body'])
);
$held = ups_request('', 'GET', UPS_PAGE);
brs_check(
    ups_isHoldingPage($held) === true && str_contains($held['body'], 'This update needs an administrator to finish it. Please try again later.') === true
    && str_contains($held['body'], 'twice') === false && str_contains($held['body'], UPS_AUTO2) === false,
    'and a stranger is told only that an administrator is needed: no reason, no file name'
);

// Switched off.
$forget();
ups_set('portal.upgrade.automatic', '0');
$answer = $go();
brs_check($said($answer) === 'admin' && $ranFile(UPS_AUTO2) === 0 && $state() === [], 'with "update by itself" switched off, nothing is started', 'answer: ' . trim($answer['body']));
ups_set('portal.upgrade.automatic', '1');

// A restore put an older database back (D-303): a person decides.
$forget();
$held = json_encode(['target' => $target, 'outcome' => 'restored']);
Brs::$writer->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue) VALUES (NULL, 'portal.upgrade.auto_state', ?)")->execute([$held]);
$copiesBefore = $copies();
$answer       = $go();
$adminPage    = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(
    $said($answer) === 'admin' && $ranFile(UPS_AUTO2) === 0 && $copies() === $copiesBefore && ups_setting('portal.installed_version') === UPS_OLD
    && $screenOf($adminPage['body']) === 'button' && str_contains($adminPage['body'], 'A backup was restored') === true,
    'AFTER A RESTORE nothing upgrades itself: no run, no safety copy, and the Upgrade page gives the button with the reason',
    'answer: ' . trim($answer['body']) . '; screen: ' . $screenOf($adminPage['body'])
);

// A run the host stopped: the record says running, and nobody holds the lock.
$forget();
$stopped = json_encode(['target' => $target, 'outcome' => 'running', 'attempts' => 1, 'started' => time()]);
Brs::$writer->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue) VALUES (NULL, 'portal.upgrade.auto_state', ?)")->execute([$stopped]);
$answer = $go();
brs_check(
    $said($answer) === 'admin' && ($state()['outcome'] ?? '') === 'failed' && ($state()['attempts'] ?? 0) === 2,
    'A RUN THAT WAS STOPPED is started again at once, not after a wait, and is counted as the second attempt',
    'answer: ' . trim($answer['body']) . '; state: ' . json_encode($state())
);

// The portal keeps only the newest ten safety copies, so the counts below
// would stand still; remove this test's own copies first.
foreach (glob($backups . '/upgrade-*', GLOB_ONLYDIR) ?: [] as $made) {
    array_map('unlink', glob($made . '/{,.}[!.]*', GLOB_BRACE) ?: []);
    rmdir($made);
}
// That failed run rightly left the portal closed; open it for what follows.
ups_set('portal.maintenance.active', '0');
ups_set('portal.maintenance.message', '');
$forget();

// An emergency shutdown (D-249) means nothing is changed by itself (D-303).
$forget();
ups_set('portal.emergency.active', '1');
$answer = $go();
$held   = ups_request('', 'GET', UPS_PAGE);
brs_check(
    $said($answer) === 'waiting' && $ranFile(UPS_AUTO2) === 0 && $state() === [] && str_contains($held['body'], 'X-Portal-Upgrade') === false
    && str_contains($held['body'], 'as a security precaution') === true,
    'DURING AN EMERGENCY SHUTDOWN nothing upgrades itself: a request starts nothing, and the holding page gives the emergency words with no script that asks',
    'answer: ' . trim($answer['body']) . '; state: ' . json_encode($state())
);
ups_set('portal.emergency.active', '0');

// A change that fails is not tried again by itself.
$copiesBefore = $copies();
$answer = $go();
$failedState = $state();
brs_check(
    $said($answer) === 'admin' && ($failedState['outcome'] ?? '') === 'failed' && ($failedState['file'] ?? '') === UPS_AUTO2 && ups_setting('portal.installed_version') === UPS_OLD,
    'A FAILED DATABASE CHANGE: the answer is "admin", the state names the change that failed, and no version was recorded',
    'answer: ' . trim($answer['body']) . '; state: ' . json_encode($failedState)
);
$copiesAfterFail = $copies();
$before = ups_counts();
$again  = [$said($go()), $said($go())];
brs_check(
    $copiesAfterFail === $copiesBefore + 1 && $again === ['admin', 'admin'] && $copies() === $copiesAfterFail && $state() === $failedState && ups_counts()['records'] === $before['records'],
    'NOT RETRIED AUTOMATICALLY: two more requests start nothing, take no further safety copy and change nothing',
    'answers: ' . implode(', ', $again) . '; copies: ' . $copiesBefore . ', ' . $copiesAfterFail . ', ' . $copies()
);
$adminPage = ups_request($jar['root'], 'GET', '/admin/upgrade');
brs_check(
    $screenOf($adminPage['body']) === 'failed' && str_contains($adminPage['body'], UPS_AUTO2) === true
    && str_contains(ups_text($adminPage['body']), 'how to put this copy back from Admin, Maintenance, Backup, and then how to put the earlier files back.') === true,
    'the Upgrade page shows "the update stopped", names the change, and gives the way back in the right order',
    'screen: ' . $screenOf($adminPage['body'])
);
$held = ups_request('', 'GET', UPS_PAGE);
brs_check(ups_isHoldingPage($held) === true && str_contains($held['body'], UPS_AUTO2) === false, 'the portal stays closed, and a stranger is not told which change');
// What INSTALL.md tells somebody to do if the portal is still closed after going back.
$switch = ups_request($jar['root'], 'GET', '/admin/settings/maintenance');
$saved  = ups_request($jar['root'], 'POST', '/admin/settings/maintenance', ['csrf_token' => ups_token($switch['body']), 'portal_maintenance_message' => '']);
brs_check(ups_setting('portal.maintenance.active') === '0' && str_contains($saved['body'], 'settings saved.') === true, 'and Admin, Settings, Maintenance mode switches the closed switch off', 'HTTP ' . $switch['status'] . ', ' . $saved['status']);
unlink($sqlDir . '/' . UPS_AUTO2);
unlink($sqlDir . '/' . UPS_AUTO);
unlink($manifestPath);
unlink($extraPath);
ups_set('portal.maintenance.active', '0');
ups_set('portal.maintenance.message', '');
ups_set('portal.installed_version', $filesVersion);
$forget();

// =============================================================================
$failed = Brs::$proofOk === false;
ups_cleanup();
echo "\n" . str_repeat('=', 78) . "\n";
printf("%d check(s) made. %s\n", Brs::$checks, $failed === true ? 'AT LEAST ONE FAILED.' : 'All passed.');
echo "The test's rows, accounts and scratch folder were removed, and the server's log setting was put back.\n";
echo "REACHED THE END\n";
exit($failed === true ? 1 : 0);
