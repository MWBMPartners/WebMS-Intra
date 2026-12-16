<?php
// Path: _install/db_state.php
/**
 * -----------------------------------------------------------------------------
 * WebMS Intra — Database State Detection 🔍
 * -----------------------------------------------------------------------------
 * Bootstrap-free helper. Given a working mysqli connection (database
 * already selected), report what the installer is looking at: empty, an
 * unfinished installation, a finished portal (older, the same or newer than
 * these files), another program's tables, or something the installer must
 * not touch. installDescribeDatabase(), at the foot of this file, is the one
 * judge of that (#1187); the installer asks it in step 2 and again in step 3
 * just before it wipes or carries on.
 *
 * It also keeps THE CHOICE made for a database that is not empty ("carry on"
 * or "wipe"), tied to the one database it was made for: see
 * installDbIdentity(), installChoiceKeep() and installChoiceHeld() at the
 * foot of this file. They live here, and not in `_install/index.php`, so
 * that tools/installer-selftest.php can load them alone and hand them every
 * case in a table.
 *
 * @package   Portal\Install
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

const DB_STATE_EMPTY             = 'empty';
const DB_STATE_PARTIAL           = 'partial';
const DB_STATE_INSTALLED_CURRENT = 'installed_current';
const DB_STATE_INSTALLED_UPGRADE = 'installed_upgrade';
const DB_STATE_FRESH_REQUIRED    = 'fresh_required';

/**
 * Probe a live mysqli connection and classify the database state.
 *
 * Nothing in the installer calls this any more: its three lock-file states
 * are unreachable, because the installer refuses to run while the lock file
 * exists (#1187). Ask installDescribeDatabase() instead.
 *
 * @param mysqli  $db              Live, database-selected connection.
 * @param string  $codeVersion     Current code version (from version.php).
 * @param array   $policy          The upgrade-policy.php array.
 * @param bool    $lockFileExists  Whether _auth_keys/.installed exists.
 *
 * @return array{state: string, installed_version: ?string,
 *                table_count: int, has_settings: bool, notes: string[]}
 */
function detectDbState(
    mysqli $db,
    string $codeVersion,
    array $policy,
    bool $lockFileExists
): array {
    $notes = [];

    // 🔍 Count portal tables (tbl* prefix) — a freshly-created database
    //    that hasn't seen any schema yet has zero.
    $tableCount = 0;
    try {
        $rs = $db->query("SHOW TABLES LIKE 'tbl%'");
        if ($rs !== false) {
            $tableCount = $rs->num_rows;
            $rs->free();
        }
    } catch (\mysqli_sql_exception $e) {
        $notes[] = 'Table enumeration failed: ' . $e->getMessage();
    }

    // 📋 Does tblSettings exist? If not, no point trying to read it.
    $hasSettings = false;
    try {
        $rs = $db->query("SHOW TABLES LIKE 'tblSettings'");
        if ($rs !== false) {
            $hasSettings = $rs->num_rows > 0;
            $rs->free();
        }
    } catch (\mysqli_sql_exception $e) {
        // Treat as no settings — we'll fall through to other heuristics.
    }

    // 🆔 Read portal.installed_version if available.
    $installedVersion = null;
    if ($hasSettings === true) {
        try {
            $stmt = $db->prepare(
                "SELECT settingValue FROM tblSettings "
                . "WHERE settingKey = 'portal.installed_version' "
                . "  AND (siteID IS NULL OR siteID = 1) "
                . "ORDER BY siteID DESC LIMIT 1"
            );
            if ($stmt !== false) {
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row !== null && is_string($row['settingValue'])) {
                    $val = trim($row['settingValue']);
                    if ($val !== '') {
                        $installedVersion = $val;
                    }
                }
            }
        } catch (\mysqli_sql_exception $e) {
            $notes[] = 'Could not read portal.installed_version: ' . $e->getMessage();
        }
    }

    // 🚏 Routing logic.
    //
    //    Empty DB                                          → fresh
    //    Tables present, .installed exists                 → already installed
    //         AND installed_version < code_version         → upgrade
    //         AND installed_version < fresh_required_below → must reinstall
    //         AND installed_version == code_version        → already installed
    //    Tables present, .installed missing                → partial install
    //         (user got into step 3 successfully but never reached step 5)
    if ($tableCount === 0) {
        return [
            'state'             => DB_STATE_EMPTY,
            'installed_version' => null,
            'table_count'       => 0,
            'has_settings'      => false,
            'notes'             => $notes,
        ];
    }

    $freshFloor = $policy['fresh_required_below'] ?? '0.0.0';

    if ($lockFileExists === true) {
        // Completed install. Compare versions.
        if ($installedVersion !== null) {
            if (version_compare($installedVersion, $freshFloor, '<')) {
                return [
                    'state'             => DB_STATE_FRESH_REQUIRED,
                    'installed_version' => $installedVersion,
                    'table_count'       => $tableCount,
                    'has_settings'      => $hasSettings,
                    'notes'             => $notes,
                ];
            }
            if (version_compare($installedVersion, $codeVersion, '<')) {
                return [
                    'state'             => DB_STATE_INSTALLED_UPGRADE,
                    'installed_version' => $installedVersion,
                    'table_count'       => $tableCount,
                    'has_settings'      => $hasSettings,
                    'notes'             => $notes,
                ];
            }
            // installed_version >= code_version → fully current.
            return [
                'state'             => DB_STATE_INSTALLED_CURRENT,
                'installed_version' => $installedVersion,
                'table_count'       => $tableCount,
                'has_settings'      => $hasSettings,
                'notes'             => $notes,
            ];
        }

        // 🪞 Lock file present but no installed_version recorded — legacy
        //    install from a build before we tracked the version. Treat
        //    as current to avoid breaking existing deployments; the next
        //    upgrade pass will record the version.
        return [
            'state'             => DB_STATE_INSTALLED_CURRENT,
            'installed_version' => null,
            'table_count'       => $tableCount,
            'has_settings'      => $hasSettings,
            'notes'             => array_merge($notes, [
                'Lock file present but portal.installed_version not recorded — assuming legacy current.',
            ]),
        ];
    }

    // No lock file but tables exist → partial install (step 3 succeeded,
    // step 5 never completed).
    return [
        'state'             => DB_STATE_PARTIAL,
        'installed_version' => $installedVersion,
        'table_count'       => $tableCount,
        'has_settings'      => $hasSettings,
        'notes'             => $notes,
    ];
}

// ---------------------------------------------------------------------------
// 🪪 The choice made for ONE database, and which database that was
// ---------------------------------------------------------------------------
// WHAT WAS WRONG (found by the check of 13 October 2026). The choice was kept
// in the session as one bare word, 'drop' or 'continue', with nothing to say
// which database it had been made for. Somebody chose "wipe" and confirmed it
// for database ONE, went Back, typed database TWO, opened the build step by
// its address and pressed "Build the tables": database TWO was wiped, and
// its uploaded files with it, though no choice had ever been made for it.
//
// THE CURE has three parts, and each stands without the others:
//   1. The choice is kept TOGETHER WITH the identity of the database it was
//      made for, and installChoiceHeld() answers "none" the moment the
//      database the installer holds is not that one.
//   2. The database step forgets any earlier choice whenever it lets a
//      database through (in `_install/index.php`).
//   3. The build step wipes only on a wipe choice held for the database it
//      is about to touch, and builds nothing into a database that is not
//      empty while no choice is held for it (also there).
//
// WHAT THIS CANNOT DO: tell two databases apart that are reached by the same
// server name, port, database name and user (a server that was swapped for
// another behind one address). And it knows nothing of what a database holds:
// the build step looks at that for itself.

/** The session key the choice is kept under. An older session may still hold a bare word there: that is "no choice". */
const INSTALL_CHOICE_KEY = 'install_action';

/**
 * The four choices: built into an empty database, carried on with, wiped
 * first, or (for a finished portal) connected to as it is, with nothing built
 * and nothing changed (#1187, D-234).
 */
const INSTALL_CHOICES = ['fresh', 'continue', 'drop', 'reconnect'];

/**
 * 🪪 Which database a set of connection details means: the server, the port,
 * the database's name and the user. NOT the password: the same database
 * reached with a corrected password is still the same database.
 *
 * The four are compared exactly as they were typed. `LOCALHOST` and
 * `localhost` are the same server, and this calls them different: that only
 * ever means a choice has to be made again, which is the safe mistake.
 *
 * @param mixed $details What step 2 kept (`host`, `user`, `name`, `port`), or
 *                       anything else when it kept nothing.
 *
 * @return string '' when the details are not a database's; otherwise text
 *                that is the same for the same four values and for no others.
 */
function installDbIdentity(mixed $details): string
{
    if (is_array($details) === false) {
        return '';
    }
    foreach (['host', 'user', 'name', 'port'] as $part) {
        if (isset($details[$part]) === false || is_scalar($details[$part]) === false) {
            return '';
        }
    }
    // JSON keeps the four apart whatever characters they hold: joined with a
    // plain separator, host "a" with name "b|c" would equal host "a|b" with
    // name "c".
    $identity = json_encode([(string) $details['host'], (int) $details['port'], (string) $details['name'], (string) $details['user']]);

    return is_string($identity) === true ? $identity : '';
}

/**
 * ✍️ Keep a choice FOR THE DATABASE THE INSTALLER HOLDS NOW (`install_db` in
 * the session). With no database held, or a word that is not a choice,
 * nothing is kept and any earlier choice is forgotten.
 */
function installChoiceKeep(string $choice): void
{
    $identity = installDbIdentity($_SESSION['install_db'] ?? null);
    if ($identity === '' || in_array($choice, INSTALL_CHOICES, true) === false) {
        installChoiceForget();

        return;
    }
    $_SESSION[INSTALL_CHOICE_KEY] = ['choice' => $choice, 'database' => $identity];
}

/**
 * 🧽 Forget the choice, whatever database it was for, and with it any proof
 * of a global administrator's password given for that choice (D-234). Typing
 * a database's details starts here, so a proof never carries over to them.
 */
function installChoiceForget(): void
{
    unset($_SESSION[INSTALL_CHOICE_KEY], $_SESSION['install_admin_proved']);
}

/**
 * 🔎 The choice held for the database the installer holds NOW, or '' when
 * there is none: no choice was made, no database is held, or the choice was
 * made for a database whose server, port, name or user differs.
 *
 * Every reader of the choice goes through here. Nothing in the installer may
 * read the session's entry directly: that is how a wipe chosen for one
 * database once reached another.
 */
function installChoiceHeld(): string
{
    $kept     = $_SESSION[INSTALL_CHOICE_KEY] ?? null;
    $identity = installDbIdentity($_SESSION['install_db'] ?? null);
    if (is_array($kept) === false || $identity === ''
        || is_string($kept['choice'] ?? null) === false || is_string($kept['database'] ?? null) === false
        || in_array($kept['choice'], INSTALL_CHOICES, true) === false
        || hash_equals($identity, $kept['database']) === false
    ) {
        return '';
    }

    return $kept['choice'];
}

// ---------------------------------------------------------------------------
// 🔎 What a database holds (#1187): THE ONE judge
// ---------------------------------------------------------------------------

/**
 * Upgrade files that once shipped under a name these files no longer have. A
 * database that recorded one of them is NOT further on than these files.
 * Established from git history on 15 December 2026 (every name that ever
 * existed in web/_sql/ against the folder as it is), and these are all three:
 *
 *   270_sign_ins_valid_from.sql               renamed to 270_sign_in_version.sql (5526bcaf)
 *   290_expense_claim_pdf_route.sql           renamed to 292_expense_claim_pdf_route.sql (4fc5fa85)
 *   300_suggestion_cancelled_while_waiting.sql  deleted, replaced by
 *                                             300_suggestion_cancelled_or_postponed_while_waiting.sql (66ee676b)
 *
 * A renamed file is counted as WAITING under its new name, which is right: it
 * has not been recorded under that name, and every migration is safe to run
 * twice. Renaming or deleting another numbered file means adding its old name
 * here.
 */
const INSTALL_RETIRED_MIGRATIONS = [
    '270_sign_ins_valid_from.sql',
    '290_expense_claim_pdf_route.sql',
    '300_suggestion_cancelled_while_waiting.sql',
];

/**
 * Look at a database and say which of these it is:
 *
 *   empty             no table whose name begins with "tbl"
 *   unreadable        it could not be looked at, so nothing may be done to it
 *   blocked           wiping it would touch something that is not the
 *                     portal's, or would leave something behind (a view, or a
 *                     link from another table into one the wipe removes)
 *   foreign           it holds "tbl" tables the install script does not make
 *   unfinished        only the portal's tables, and no version recorded
 *   finished-unclear  a version is recorded, but the list of upgrades or the
 *                     table of accounts is missing or cannot be read
 *   finished-newer    a finished portal that has been upgraded further than
 *                     these files
 *   finished-older    a finished portal with upgrades still to apply
 *   finished-same     a finished portal that needs no upgrade
 *
 * OLDER, SAME OR NEWER IS DECIDED BY THE LIST OF UPGRADES ALREADY APPLIED
 * (`tblMigrations`, against the numbered files in `$sqlDir`), and the recorded
 * version is only a second signal. The version cannot decide it: it is set
 * once, when a release is built (D-024), so `main` and a branch with 149 more
 * upgrades both answer 1.4.1. REJECTED: comparing versions alone, which would
 * call a portal from `main` "the same" as these files.
 *
 * WHAT IT CANNOT DO
 *   - Know whose a table really is. "This portal's" means a table the install
 *     script makes, by name. Measured when this was written (#1187): no
 *     numbered migration has ever dropped or renamed a table, and every table
 *     the last release makes is still in the install script, so today a "tbl"
 *     table it does not know is not an old release's leftover. If a migration
 *     ever removes a table, that table will be called somebody else's.
 *   - See a link into the portal's tables from a database this database user
 *     may not look at: `information_schema` shows only what the user may see.
 *   - Tell an upgrade file that was renamed or withdrawn from one that is
 *     newer than these files, unless its old name is in
 *     INSTALL_RETIRED_MIGRATIONS: both are "recorded, and not among the files".
 *   - Say anything about tables whose names do not begin with "tbl", except a
 *     link from one of them. The wipe never touches those.
 *
 * It needs none of the installer's constants, so that
 * tools/installer-selftest.php can call it on databases of its own.
 *
 * @param mysqli $db          Live connection, with the database chosen.
 * @param string $sqlDir      The folder holding full_schema.sql and the numbered upgrade files.
 * @param string $codeVersion The version of the files (version.php).
 *
 * @return array{kind: string, installed_version: ?string, table_count: int,
 *               ours: int, notOurs: list<string>, blockers: list<string>,
 *               waiting: int, unknownApplied: int, has_settings: bool,
 *               notes: list<string>, secrets: int, usableAdmins: int}
 *         For 'finished-unclear', `notes` names the table that was missing or
 *         could not be read. `secrets` is how many secret settings hold a
 *         value (they are locked with the portal's key file) and
 *         `usableAdmins` how many switched-on global administrators have a
 *         password that could be typed (D-234). Both are counted only for the
 *         unfinished and finished kinds, are 0 when the table they are in is
 *         not there, and are -1 when it is there and could not be read.
 */
function installDescribeDatabase(mysqli $db, string $sqlDir, string $codeVersion): array
{
    $found = [
        'kind' => 'unreadable', 'installed_version' => null, 'table_count' => 0,
        'ours' => 0, 'notOurs' => [], 'blockers' => [], 'waiting' => 0,
        'unknownApplied' => 0, 'has_settings' => false, 'notes' => [],
        'secrets' => 0, 'usableAdmins' => 0,
    ];

    // 1. Everything named tbl…, with whether it is a table or a view.
    $rows = [];
    try {
        $rs = $db->query("SHOW FULL TABLES LIKE 'tbl%'");
        if (($rs instanceof mysqli_result) === false) {
            return $found;
        }
        while (is_array($row = $rs->fetch_row()) === true) {
            $rows[] = [(string) $row[0], strtoupper((string) ($row[1] ?? ''))];
        }
        $rs->free();
    } catch (\mysqli_sql_exception) {
        return $found;
    }
    $found['table_count'] = count($rows);

    // 2. None at all.
    if ($rows === []) {
        $found['kind'] = 'empty';

        return $found;
    }

    // 3. Which of them the install script makes. Capitals are ignored,
    //    because some database servers store every table name in small letters.
    $script = @file_get_contents($sqlDir . DIRECTORY_SEPARATOR . 'full_schema.sql');
    if (is_string($script) === false
        || (int) preg_match_all('/CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`?(tbl[A-Za-z0-9_]+)`?/i', $script, $made) < 1
    ) {
        return $found;
    }
    $scriptMakes = array_flip(array_map('strtolower', $made[1]));
    $present     = [];
    foreach ($rows as [$name, $type]) {
        if ($type === 'VIEW') {
            // The wipe lists a view and cannot remove it, and the install
            // script makes none, so it is never the portal's.
            $found['blockers'][] = 'view:' . $name;
        } elseif (isset($scriptMakes[strtolower($name)]) === true) {
            $found['ours']++;
            $present[strtolower($name)] = true;
        } else {
            $found['notOurs'][] = $name;
        }
    }
    sort($found['notOurs'], SORT_STRING);
    $found['has_settings'] = isset($present['tblsettings']);

    // 4. A table the wipe would NOT remove, pointing into one it would.
    try {
        $rs = $db->query(
            'SELECT DISTINCT `TABLE_SCHEMA`, `TABLE_NAME`, `REFERENCED_TABLE_NAME` '
            . 'FROM `information_schema`.`KEY_COLUMN_USAGE` '
            . "WHERE `REFERENCED_TABLE_SCHEMA` = DATABASE() AND `REFERENCED_TABLE_NAME` LIKE 'tbl%' "
            . "AND NOT (`TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE 'tbl%')"
        );
        if (($rs instanceof mysqli_result) === false) {
            return $found;
        }
        while (is_array($row = $rs->fetch_row()) === true) {
            $found['blockers'][] = 'link:' . $row[0] . '.' . $row[1] . '>' . $row[2];
        }
        $rs->free();
    } catch (\mysqli_sql_exception) {
        return $found;
    }
    sort($found['blockers'], SORT_STRING);
    if ($found['blockers'] !== []) {
        $found['kind'] = 'blocked';

        return $found;
    }

    // 5. Somebody else's tables, among or instead of the portal's.
    if ($found['notOurs'] !== []) {
        $found['kind'] = 'foreign';

        return $found;
    }

    // 6. What keeping this database's data would involve. Without the table of
    //    accounts or the table of passwords nobody could prove anything, so
    //    that is 0; a table that is there and cannot be read is -1, which every
    //    caller treats as "there may be some".
    if ($found['has_settings'] === true) {
        $found['secrets'] = installCountOrMinusOne(
            $db,
            'SELECT COUNT(*) FROM `tblSettings` WHERE `isSensitive` = 1 AND `settingValue` <> \'\''
        );
    }
    if (isset($present['tblusers'], $present['tbllocalaccounts']) === true) {
        // "A password that could be typed" is exactly one row holding a hash
        // that is not empty (#728): the same rule installProveGlobalAdmin() applies.
        $found['usableAdmins'] = installCountOrMinusOne(
            $db,
            'SELECT COUNT(*) FROM `tblUsers` AS `u` WHERE `u`.`isRootAdmin` = 1 AND `u`.`isActive` = 1 '
            . 'AND (SELECT COUNT(*) FROM `tblLocalAccounts` AS `a` WHERE `a`.`userID` = `u`.`userID`) = 1 '
            . 'AND EXISTS (SELECT 1 FROM `tblLocalAccounts` AS `b` WHERE `b`.`userID` = `u`.`userID` AND `b`.`passwordHash` <> \'\')'
        );
    }

    // 7. Was an installation ever recorded as finished? Only the
    //    installation-wide row says so (#1193). A row of this name belonging
    //    to one organisation is nobody's record of the installation: the
    //    portal's own start-up passes over it, and reading it here called an
    //    unfinished database a finished portal.
    if ($found['has_settings'] === true) {
        try {
            $rs  = $db->query(
                'SELECT `settingValue` FROM `tblSettings` '
                . "WHERE `settingKey` = 'portal.installed_version' "
                . 'AND `siteID` IS NULL LIMIT 1'
            );
            $row = $rs instanceof mysqli_result ? $rs->fetch_assoc() : null;
            if (is_array($row) === true && is_string($row['settingValue']) === true && trim($row['settingValue']) !== '') {
                $found['installed_version'] = trim($row['settingValue']);
            }
        } catch (\mysqli_sql_exception $e) {
            $found['notes'][] = 'Could not read portal.installed_version: ' . $e->getMessage();
        }
    }
    if ($found['installed_version'] === null) {
        $found['kind'] = 'unfinished';

        return $found;
    }

    // 8. A finished portal. Without its list of upgrades or its table of
    //    accounts, nothing more can be said about it.
    $found['kind'] = 'finished-unclear';
    if (isset($present['tblmigrations']) === false) {
        $found['notes'][] = 'tblMigrations';

        return $found;
    }
    $applied = [];
    try {
        $rs = $db->query('SELECT `filename` FROM `tblMigrations`');
        if (($rs instanceof mysqli_result) === false) {
            $found['notes'][] = 'tblMigrations';

            return $found;
        }
        while (is_array($row = $rs->fetch_row()) === true) {
            $applied[(string) $row[0]] = true;
        }
        $rs->free();
    } catch (\mysqli_sql_exception) {
        $found['notes'][] = 'tblMigrations';

        return $found;
    }
    if (isset($present['tblusers']) === false) {
        $found['notes'][] = 'tblUsers';

        return $found;
    }

    // 9 and 10. Further on than these files, behind them, or level.
    $paths = glob($sqlDir . DIRECTORY_SEPARATOR . '[0-9][0-9][0-9]_*.sql');
    if (is_array($paths) === false || $paths === []) {
        // No upgrade files to compare with: these files cannot say anything.
        $found['kind'] = 'unreadable';

        return $found;
    }
    $files                   = array_fill_keys(array_map('basename', $paths), true);
    $found['waiting']        = count(array_diff_key($files, $applied));
    $found['unknownApplied'] = count(array_diff_key($applied, $files, array_fill_keys(INSTALL_RETIRED_MIGRATIONS, true)));
    $version                 = $found['installed_version'];
    if ($found['unknownApplied'] > 0 || version_compare($version, $codeVersion, '>') === true) {
        $found['kind'] = 'finished-newer';
    } elseif ($found['waiting'] > 0 || version_compare($version, $codeVersion, '<') === true) {
        $found['kind'] = 'finished-older';
    } else {
        $found['kind'] = 'finished-same';
    }

    return $found;
}

/**
 * One number from a COUNT query, or -1 when the database would not answer.
 */
function installCountOrMinusOne(mysqli $db, string $sql): int
{
    try {
        $rs = $db->query($sql);
        if (($rs instanceof mysqli_result) === false) {
            return -1;
        }
        $row = $rs->fetch_row();
        $rs->free();

        return is_array($row) === true ? (int) $row[0] : -1;
    } catch (\mysqli_sql_exception) {
        return -1;
    }
}

/**
 * 🔐 Is this the e-mail address and password of a switched-on global
 * administrator of the portal in this database? (#1187, D-234.)
 *
 * This is a proof and not a sign-in: no portal session is started. It only
 * READS. It is in this file, and not in index.php with its caller, because
 * check_one_password_writer.py reads everything from one SQL write verb to the
 * next as one statement, and takes a read of `passwordHash` below a write in
 * the same file for a second place that stores passwords.
 *
 * Exactly one account with that address that is switched on and a global
 * administrator, and exactly one password row for it that is not empty (an
 * empty hash is the portal's "no usable password" mark, #728; with two rows
 * there is no saying which is meant, so neither is). When there is no such
 * account the password is still checked, against a hash nobody's password
 * matches, so that "no such administrator" and "wrong password" take about the
 * same time. Neither value is ever logged.
 *
 * @return int The account's number, or 0.
 */
function installProveGlobalAdmin(\mysqli $db, string $email, string $password): int
{
    $userId = 0;
    $hash   = '';
    try {
        $stmt = $db->prepare(
            'SELECT `userID` FROM `tblUsers` WHERE `emailAddress` = ? AND `isRootAdmin` = 1 AND `isActive` = 1 LIMIT 2'
        );
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $people = $stmt->get_result()->fetch_all(MYSQLI_NUM);
        $stmt->close();
        if (count($people) === 1) {
            $found = (int) $people[0][0];
            $stmt  = $db->prepare('SELECT `passwordHash` FROM `tblLocalAccounts` WHERE `userID` = ? LIMIT 2');
            $stmt->bind_param('i', $found);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_NUM);
            $stmt->close();
            if (count($rows) === 1 && (string) $rows[0][0] !== '') {
                $userId = $found;
                $hash   = (string) $rows[0][0];
            }
        }
    } catch (\mysqli_sql_exception) {
        return 0;
    }
    if ($userId === 0) {
        password_verify($password, '$2y$12$1fs6l5unA5pMHiQ66fhmHe8kInMFG6.Y7ITnuX8cExtd5D.K7DD82');

        return 0;
    }

    return password_verify($password, $hash) === true ? $userId : 0;
}

/**
 * 🔁 Does a choice made on a page still fit what the database holds now?
 *
 * "Carry on" stands only while the database is an unfinished installation.
 * "Wipe" stands only while the database is the same kind as the page said, is
 * a kind that may be wiped at all, and holds the same tables that are not the
 * portal's (the ones the page named).
 *
 * @param string              $choice 'continue' or 'drop'.
 * @param array<string,mixed> $drawn  What installDescribeDatabase() answered when the page was drawn.
 * @param array<string,mixed> $now    What it answers now.
 */
function installChoiceStillStands(string $choice, array $drawn, array $now): bool
{
    $kind = (string) ($now['kind'] ?? '');
    if ($choice === 'continue') {
        return $kind === 'unfinished';
    }
    if ($choice !== 'drop' || in_array($kind, ['', 'unreadable', 'blocked', 'empty'], true) === true
        || $kind !== ($drawn['kind'] ?? null)
    ) {
        return false;
    }
    $names = static function (mixed $list): array {
        $names = array_map(static fn (mixed $name): string => strtolower((string) $name), is_array($list) === true ? $list : []);
        sort($names, SORT_STRING);

        return $names;
    };

    return $names($now['notOurs'] ?? []) === $names($drawn['notOurs'] ?? []);
}

/**
 * 🗣️ The things that stop a wipe, in words, from the `blockers` of
 * installDescribeDatabase(). Plain text: whoever prints it escapes it.
 *
 * @param list<string> $blockers
 */
function installBlockersInWords(array $blockers): string
{
    $words = [];
    foreach ($blockers as $blocker) {
        if (str_starts_with($blocker, 'view:') === true) {
            $words[] = 'a view called ' . substr($blocker, 5);
        } elseif (str_starts_with($blocker, 'link:') === true && ($at = strrpos($blocker, '>')) !== false) {
            $words[] = 'a link from the table ' . substr($blocker, 5, $at - 5) . ' to the portal\'s table ' . substr($blocker, $at + 1);
        }
    }

    return implode('; ', $words);
}
