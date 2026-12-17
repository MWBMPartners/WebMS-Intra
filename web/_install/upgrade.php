<?php
// Path: _install/upgrade.php
/**
 * -----------------------------------------------------------------------------
 * WebMS Intra — Upgrade Handler
 * -----------------------------------------------------------------------------
 * Web-based upgrade process for existing installations. Detects the current
 * schema version by checking tblMigrations, then runs any pending SQL
 * migrations in order.
 *
 * This file bootstraps the portal normally (requires a working config) and
 * uses the existing Migrator class to run pending migrations.
 *
 * Access: UMBRELLA administrators only. This reshapes the database for the
 *         whole installation, so a site administrator is not enough.
 *
 * STORED SECRETS ARE ENCRYPTED HERE TOO (#497; the owner's decision of
 * 13 September 2026). Straight after the migrations, every secret setting
 * that is still stored as readable text is encrypted in place, and the page
 * says what was done, by NAME and never by value. The rules that keep it from
 * losing a secret are at SecretSettings::repairStoredRows(). It runs on every
 * press of the button, and a second run changes nothing the first one did.
 *
 * TWO THINGS IT DOES EVERY TIME IT IS OPENED (#499, #500), with or without
 * a press of the button:
 *   - It says which copy of the portal this is and how that was decided
 *     (the portal's start-up decided it, in Portal\Core\Channel; this page
 *     only puts the answer into words).
 *   - It puts back the "refuse everything" file in the three private folders
 *     the installation makes for itself (_auth_keys, _uploads, _backups)
 *     wherever it is missing or holds no rule (empty, comments only, or
 *     cut short), and says so. An installation made
 *     before the installer wrote those files gets them this way. What that
 *     file can and cannot do is at the top of install_common.php.
 *
 * A BUTTON IS OFFERED WHEREVER ONE CAN SAFELY DO SOMETHING (#499): "Run N
 * Pending Migration(s)" when a database upgrade is waiting, and "Finish the
 * upgrade" when none is but the recorded version is behind the files'. NONE
 * is offered when this page can list no upgrade and cannot tell whether one
 * is waiting (the _sql folder or the table of applied upgrades cannot be
 * read): a button could then only make things worse, and the page says what
 * to do instead, by cause. Until 13 October 2026 a button was drawn only
 * when an upgrade was waiting, and it was the only thing that recorded the
 * version: a newer package with no database upgrade in it left the portal
 * on the holding page with nothing to press.
 *
 * "FINISH THE UPGRADE" TAKES NO SNAPSHOT, AND CAN STILL CHANGE ROWS. No
 * migration runs, so there is nothing of that kind to undo. But the step
 * that follows every press encrypts, in place, any stored secret that is
 * still kept as readable text; the secret is the same afterwards, and the
 * page names each one. (This comment and the card used to say that nothing
 * in the database changes. A check on 13 October 2026 watched a row change,
 * with no snapshot taken.)
 *
 * THIS BUTTON IS THE ONLY THING THAT RECORDS THE VERSION after installation.
 * The portal never records it by itself (it did for a few hours, and that
 * opened a hole: see the top of Portal\Core\Maintenance, where the holding
 * page's rule and the one statement that records the version live). With
 * nothing waiting the portal is open all the same, and until this button is
 * pressed every request asks the database whether an upgrade is waiting; the
 * page says so.
 *
 * OLD ACTIVITY RECORDS ARE CLEANED FROM HERE (#622), in pieces, by
 * Portal\Core\ActivityLogCleaner. Records written before October 2026 hold
 * the browser session's identifier (the sign-in cookie) and a copy of the
 * whole session. Cleaning them as part of a database upgrade file took three
 * minutes for 500,000 records, which a host would cut off, so it is done
 * here instead: for about 20 seconds after upgrade files have run on a press
 * of the upgrade button, and again on each press of "Clean the old records",
 * which is offered while any are left and no upgrade file is waiting. IT IS NOT PART OF THE UPGRADE GATE. The version is recorded and
 * the portal is opened BEFORE the cleaning starts, and that button closes
 * nothing, takes no snapshot, runs no upgrade file and records no version.
 * The page says what is true meanwhile: new records are safe, the old
 * backup codes are gone, and an old record not yet cleaned still holds what
 * it held.
 *
 * EVERY ADDRESS THIS PAGE WRITES is built by Site::url() (#536): its three
 * redirects and its breadcrumb used to be written out as "/admin/upgrade"
 * and "/admin". Where organisations are told apart by the first part of the
 * address, those sent an administrator of one organisation to the default
 * one in the middle of an upgrade.
 *
 * @package   Portal\Install
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.4.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/84
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/499
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/536
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

// Load the full portal bootstrap (requires working config)
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR . 'bootstrap.php';

// 🧰 What this page shares with the installer: the private folders' "refuse
//    everything" file, and the words for the channel.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'install_common.php';

use Portal\Core\ActivityLogCleaner;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\FeedAdmin;
use Portal\Core\Maintenance;
use Portal\Core\Migrator;
use Portal\Core\Router;
use Portal\Core\SecretSettings;
use Portal\Core\Site;

// Require authentication and admin access
Auth::requireLogin();

// 🔐 UMBRELLA ADMINISTRATORS ONLY - not simply "an administrator".
//
//    This page changes the shape of the database for the WHOLE installation.
//    On a portal shared by several organisations, an administrator of one of
//    them has no business reshaping the database underneath all the others.
//
//    App::isAdmin() would have allowed exactly that: it returns true for a site
//    administrator, and for the older plain "admin" flag, as well as for an
//    umbrella administrator. App::isUmbrellaAdmin() is the narrow check, and it
//    is the right one here.
//
//    On the ordinary single-organisation install the owner IS the umbrella
//    administrator, so nothing is taken away from anybody in practice.
if (App::isUmbrellaAdmin() === false) {
    Router::renderError(403);
    return;
}

// 🔢 Is the recorded version behind the files', and could the portal tell
//    whether a database upgrade is waiting? Asked BEFORE the Migrator is made,
//    because making it creates the table of applied upgrades when that table
//    is missing, which is one of the two reasons the portal could not tell.
$versionBehind = Maintenance::versionIsBehind();
$whyUnknown    = Maintenance::whyUpgradeUnknown();
$unknownCause  = Maintenance::upgradeUnknownCause(); // which of four causes: decides the advice
$versionRecorded = false; // true once this press has recorded the version

// 🛟 THE LIST OF WAITING UPGRADES, WHICH MAY NOT BE READABLE.
//
//    WHAT WAS WRONG: these two lines stood outside any try. When the table
//    of applied upgrades was THERE but could not be read (a column renamed,
//    the database user's right to read it taken away), the list threw and
//    this page was "Server Error", HTTP 500. That was the one state in which
//    the health page sent an administrator here "to be told why, and what
//    to do" (found by a check on 13 October 2026).
//
//    Now the page is drawn, with the reason in the "could not tell" box
//    further down and NO button: $migrator stays null, nothing is listed,
//    and a form sent anyway is sent back (see the refusal below).
$migrator = null;
$pending  = [];
try {
    $migrator = new Migrator($mysqli);
    $pending  = $migrator->pending();
} catch (\Throwable $listFailed) {
    $migrator = null;
    $pending  = [];
    if ($whyUnknown === '') {
        // The gate had no reason to ask (the versions are not behind), so
        // ask now, for the reason in words and for its cause.
        $asked        = Migrator::waiting($mysqli);
        $whyUnknown   = $asked['why'] !== '' ? $asked['why']
            : 'the database\'s list of upgrades already applied (the table tblMigrations) could not be read. The database said: '
                . rtrim($listFailed->getMessage(), '. ');
        $unknownCause = $asked['cause'] !== '' ? $asked['cause'] : 'table-unreadable';
    }
    // A table that is missing AND could not be made again gets the advice
    // for one that cannot be read: there is no button to point to.
    if ($unknownCause === 'table-missing') {
        $unknownCause = 'table-unreadable';
    }
}
$results  = [];
$error    = '';
$ranMigrations = false;
// 🚩 Set when this run went ahead although its own snapshot cannot be put back
//    whole (see "A SNAPSHOT THAT CANNOT BE PUT BACK WHOLE" below): the words to
//    show beside the results.
$ranWithoutWayBack = '';
$unplacedAfterUpgrade = 0; // #533 — only computed for real after a run; see below
$siteCountAfterUpgrade = 0; // #1138 item 7 — how many organisations, for the card's reason
$apiNotice = ['calendars' => 0, 'organisations' => 0]; // #514 part 8 — see below
$secretRepair = null; // #497 — what the repair of stored secrets did; null until a run
$cleanResult  = null; // #622 — what the cleaning of old activity records did on this press; null when it did not run

// 🧹 #622: one call of the cleaner, and its record in the activity log. It
//    works for about 20 seconds and never throws. TimeLimit never lowers a
//    limit; it is asked for because some servers count waiting for the
//    database against PHP's ordinary 30 seconds.
//    NULL WHEN THERE IS NOTHING TO GO THROUGH (a new installation, or a
//    cleaning finished long ago): then nothing runs, nothing is recorded and
//    the page shows no card. Without that, every upgrade for ever would end
//    with "0 old activity records were cleaned".
$cleanOldRecords = static function (int $byUserId) use ($mysqli): ?array {
    if (ActivityLogCleaner::left($mysqli) === 0) {
        return null;
    }
    \Portal\Core\TimeLimit::atLeast(120);
    $result = ActivityLogCleaner::run($mysqli);
    try {
        \Portal\Core\Logger::activity('ActivityLogCleaned', ActivityLogCleaner::inWords($result), $byUserId);
    } catch (\Throwable $ignored) {
        unset($ignored);
    }

    return $result;
};

// Handle POST to run migrations
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
        $_SESSION['flash_type'] = 'danger';
        // 🔁 Back to the page the visitor is actually on.
        //
        //    This used to send them to /install/upgrade.php, which is wrong
        //    twice over. The folder is _install, not install - and no address
        //    ending in .php is served at all, because .htaccess answers 404 for
        //    every one of them. So a mistyped or expired form token sent the
        //    administrator to a "page not found" instead of back to the form,
        //    in the middle of upgrading their database.
        //
        //    This file is reached at /admin/upgrade, through a one-line proxy
        //    at _apps/admin/upgrade.php. That is the address to return to,
        //    built by Site::url() so that it keeps the organisation's part
        //    of the address where organisations are told apart that way.
        header('Location: ' . Site::url('admin/upgrade'));
        exit();
    }

    $userId = (int) ($_SESSION['user_id'] ?? 0);

    // 🧹 #622: "Clean the old records". It runs the cleaner and NOTHING else
    //    on this page: the portal is not closed, no snapshot is taken, no
    //    upgrade file runs and no version is recorded. What it did is shown
    //    once, at the top of the page the browser is sent back to, so that
    //    pressing "reload" there does not send the form again.
    //    Refused while a database upgrade is waiting or the list of upgrades
    //    cannot be read: the button is not drawn then, and the upgrade button
    //    does the cleaning after the upgrade files.
    if ((string) (is_string($_POST['clean_old_records'] ?? null) === true ? $_POST['clean_old_records'] : '') === '1') {
        if ($migrator !== null && $pending === []) {
            $cleaned = $cleanOldRecords($userId);
            if ($cleaned === null) {
                $_SESSION['flash_msg']  = 'No old activity records are left to clean.';
                $_SESSION['flash_type'] = 'success';
            } else {
                $_SESSION['flash_msg']  = ActivityLogCleaner::inWords($cleaned);
                $_SESSION['flash_type'] = ($cleaned['busy'] === true || $cleaned['error'] !== '') ? 'warning' : ($cleaned['finished'] === true ? 'success' : 'info');
            }
        } else {
            $_SESSION['flash_msg']  = 'The old activity records were not cleaned, because a database upgrade is waiting or could not be '
                                    . 'checked for. Run the upgrade first: it starts the cleaning when its files have run.';
            $_SESSION['flash_type'] = 'warning';
        }
        header('Location: ' . Site::url('admin/upgrade'));
        exit();
    }

    // ⏩ #1192: the database is ahead of these files. Both of the remaining
    //    things a form here can ask for (run what is listed, finish and
    //    record the version) would take it backwards. Refused here, before
    //    the portal is closed and before any snapshot. No button is drawn in
    //    this state, but hiding a button stops nobody: this is the refusal.
    if (Maintenance::databaseIsAhead() === true) {
        $_SESSION['flash_msg']  = 'Nothing was run and nothing was recorded: the database is ahead of these files. See the box below.';
        $_SESSION['flash_type'] = 'warning';
        header('Location: ' . Site::url('admin/upgrade'));
        exit();
    }

    // 🚫 The portal could not tell whether a database upgrade is waiting, and
    //    this page lists none (the _sql folder cannot be read, or is empty).
    //    Running "nothing" would record the version and open the portal on a
    //    guess. Nothing is run; the page says why and what to do. No button
    //    is drawn in this state, so this is for a form sent some other way.
    //    The same when the list of upgrades could not be read at all.
    if ($migrator === null || ($pending === [] && $whyUnknown !== '')) {
        header('Location: ' . Site::url('admin/upgrade'));
        exit();
    }

    // 🚧 Maintenance gate: lock public access for the duration of the
    //    migration run. Non-admin requests will see the maintenance page;
    //    admins (and the routes on the allow-list) can still reach the
    //    upgrader / backup UI. Clearing happens at the end of this block,
    //    AND we update portal.installed_version on success so the
    //    version-drift check also stops firing.
    \Portal\Core\Maintenance::setActive(
        true,
        'Applying database migrations — please wait.'
    );

    // 📦 A snapshot is taken before any migration runs, one file per table,
    //    in web/_backups/upgrade-YYYYMMDD-HHMMSS/. See DbBackup.php. It is
    //    taken unless the portal.upgrade.backup.enabled setting is 0
    //    (default: on).
    //
    //    IF THE SNAPSHOT FAILS, THE UPGRADE STOPS. Nothing is migrated, the
    //    portal is reopened, and the reason is stored and shown at the top
    //    of this page when it is drawn again (see "Show, once, the message"
    //    further down). Until October 2026 the reason was stored and NEVER
    //    shown: the page simply came back with the migration still waiting.
    //    (This comment also used to say a failed backup did not block the
    //    upgrade. The code below has always blocked it, and that is the
    //    right way round: an upgrade with no way back is the thing the
    //    snapshot exists to prevent.)
    //
    //    ⏱️ A snapshot of a large database takes longer than PHP's ordinary
    //    limit of 30 seconds, and until #579 nothing here asked for more.
    //    TimeLimit never lowers a limit. What it cannot do is stop the HOST
    //    ending the request; if that happens no migration has run, and the
    //    unfinished snapshot folder is listed as unfinished and removed by a
    //    later upgrade once it is a day old.
    //
    //    NOT TAKEN WHEN NOTHING IS WAITING (#499): no migration is about to
    //    run. WHAT THAT LEAVES WITHOUT A SNAPSHOT: the stored-secrets step
    //    further down still runs, and it rewrites, in place, any secret kept
    //    as readable text. The secret is the same afterwards; the row is not.
    $backupSetting = (string) (\Portal\Core\App::settings()['portal']['upgrade']['backup']['enabled'] ?? '1');
    $backupResult  = null;
    if ($backupSetting === '1' && $pending !== []) {
        \Portal\Core\TimeLimit::atLeast(900);
        $backup = new \Portal\Core\DbBackup($mysqli);
        $backupResult = $backup->snapshot('pre-upgrade-' . PORTAL_VERSION);
        if ($backupResult['success'] === false) {
            // 💬 What went wrong, and what to do about the CAUSE. This used
            //    to end by naming the setting that skips the backup. That
            //    invited the one thing the backup is there to prevent, an
            //    upgrade with no way back, at the very moment somebody was
            //    stuck and in a hurry. The recovery guide is where that
            //    switch is described, with when it is acceptable to use it.
            //    (The reason can name a folder on the server. Only a global
            //    administrator reaches this page, and they need it.)
            $reason = rtrim((string) ($backupResult['error'] ?? 'The backup gave no reason.'));
            if (in_array(substr($reason, -1), ['.', '!', '?'], true) === false) {
                $reason .= '.';
            }
            $_SESSION['flash_msg']  = 'Backup failed, so the upgrade was not started. Nothing has been changed. '
                                    . 'The reason: ' . $reason . ' What to do: put that right, then press the '
                                    . 'button again. If the reason names a folder, check that the folder exists, '
                                    . 'that the portal is allowed to write to it, and that the disk is not full. '
                                    . 'The recovery guide covers the other causes.';
            $_SESSION['flash_type'] = 'danger';
            // '' takes the words "Applying database migrations" away again
            // with the switch: see where the run ends, further down.
            \Portal\Core\Maintenance::setActive(false, '');
            header('Location: ' . Site::url('admin/upgrade'));
            exit();
        }

        // 🚩 A SNAPSHOT THAT CANNOT BE PUT BACK WHOLE STOPS THE UPGRADE TOO.
        //
        //    The snapshot was taken, but it holds a value that is not on its
        //    column's list of choices, and a restore refuses such a value
        //    (DbBackup::unlistedWarning() explains). So if a migration went
        //    wrong there would be NO way back, which is the one thing this
        //    snapshot is taken to prevent, and until October 2026 nobody
        //    would have known until they tried to put it back. The upgrade
        //    stops here, nothing is migrated, and the page says which table
        //    and column, how many values, and what to do.
        //
        //    A global administrator may go on all the same, deliberately: the
        //    page then offers a second button that sends
        //    `go_on_without_way_back=1`. That is for somebody who has another
        //    backup they trust (the host's own, say) and cannot mend the rows
        //    first. It is written to the activity log and said on the page.
        //    (What is acted on is that field in a request carrying a valid
        //    form token from a global administrator, not the session mark
        //    that makes the button appear: the mark only decides what the
        //    page shows.)
        //    Carrying on with only a warning was considered and not done: a
        //    warning shown AFTER the migrations have run is too late to act
        //    on. Refusing with no way forward was not done either: the mend
        //    needs a database tool some customers do not have to hand.
        if ($backupResult['warnings'] !== []) {
            $cannotGoBack = implode(' ', $backupResult['warnings']);
            $snapshotName = basename((string) $backupResult['directory']);
            if ((string) (is_string($_POST['go_on_without_way_back'] ?? null) === true ? $_POST['go_on_without_way_back'] : '') !== '1') {
                $_SESSION['flash_msg']  = 'The upgrade was NOT started, and nothing has been changed. The snapshot taken '
                                        . 'just now (' . $snapshotName . ') is meant to be the way back if the upgrade goes '
                                        . 'wrong, and it could not be used for that. ' . $cannotGoBack . ' Once the rows '
                                        . 'are mended, press the upgrade button again: it takes a new snapshot of its own. '
                                        . 'If you have another backup of the database that you trust, you may go on '
                                        . 'without this one: use the second button below.';
                $_SESSION['flash_type'] = 'danger';
                // Shown once, like the message: the second button appears
                // only on the page this refusal leads to.
                $_SESSION['upgrade_may_go_on'] = true;
                \Portal\Core\Maintenance::setActive(false, '');
                header('Location: ' . Site::url('admin/upgrade'));
                exit();
            }
            // Going on, deliberately. Recorded first, so that the record does
            // not depend on how the migrations end; a failure to record must
            // not be what stops (or seems to stop) the upgrade.
            $ranWithoutWayBack = 'This upgrade was run WITHOUT a way back, because a global administrator chose to go on. '
                               . 'Its snapshot (' . $snapshotName . ') was taken, but: ' . $cannotGoBack;
            try {
                \Portal\Core\Logger::activity(
                    'UpgradeWithoutWayBack',
                    'The upgrade was run although its own snapshot (' . $snapshotName . ') cannot be put back whole. '
                    . $cannotGoBack,
                    $userId
                );
            } catch (\Throwable $ignored) {
                unset($ignored);
            }
        } else {
            // 🗄️ Keep the newest N FINISHED snapshots and remove older ones.
            //    The one just taken is the newest, so it is always kept.
            //    Unfinished folders are not counted and are removed only once
            //    nothing in them has changed for 24 hours (see DbBackup::prune()).
            //
            //    NOT done when the new snapshot cannot be put back whole (the
            //    branch above): an older snapshot must never be removed to
            //    make room for one that is no use as a way back.
            $keepN = (int) (\Portal\Core\App::settings()['portal']['upgrade']['backup']['keep_last_n'] ?? 10);
            $backup->prune($keepN);
        }
    }

    // 🔐 #497: which settings are readable text because they are not marked
    //    as secrets at all? Taken BEFORE the migrations, because migration 214
    //    puts the mark back on the secrets the old Settings page took it
    //    from, and after that a long token of hex digits cannot be told from
    //    text encrypted with another key. Fingerprints only. See
    //    SecretSettings::readableBefore().
    $readableBefore = SecretSettings::readableBefore($mysqli);

    $results = $migrator->runAll($userId);
    $ranMigrations = true;
    $pending = $migrator->pending(); // Refresh pending list
    // 🧹 What the gate found out at the START of this request ("one database
    //    upgrade is waiting") is no longer true. Left in place, the card
    //    below once said that sentence beside "nothing is waiting".
    Maintenance::forgetVersionState();

    // 🔐 #497: encrypt, in place, every secret still stored as readable text.
    //    AFTER the migrations, so that it sees the marks migration 214 has
    //    just put back; and whether or not every migration succeeded, because
    //    it only ever touches rows that ARE marked. It never throws and never
    //    stops for one row (see SecretSettings::repairStoredRows()), so it
    //    cannot be what leaves the portal closed. What it did is shown below,
    //    by name, and written to the activity log, by name.
    $secretRepair = SecretSettings::repairStoredRows($mysqli, $readableBefore);
    try {
        \Portal\Core\Logger::activity(
            'SecretSettingsRepaired',
            sprintf(
                'Stored secrets after the upgrade: %d encrypted now (%s); %d already encrypted; %d left as readable text (%s); '
                . '%d that cannot be read (%s); %d changed while the upgrade ran (%s)%s',
                count($secretRepair['encrypted']),
                implode(', ', $secretRepair['encrypted']),
                $secretRepair['alreadyProtected'],
                count($secretRepair['leftReadable']),
                implode(', ', $secretRepair['leftReadable']),
                count($secretRepair['cannotBeRead']),
                implode(', ', $secretRepair['cannotBeRead']),
                count($secretRepair['changedMeanwhile']),
                implode(', ', $secretRepair['changedMeanwhile']),
                $secretRepair['keyFileMissing'] === true ? '; the key file is missing, empty or unreadable, so nothing was encrypted' : ''
            ),
            $userId
        );
    } catch (\Throwable $ignored) {
        unset($ignored);
    }

    // 🛡️ #533: how many accounts, across the WHOLE installation, still
    //    belong to no organisation after migration 199 has had its chance
    //    to run. On a single-organisation portal this is 0 unless 199
    //    itself failed — which is exactly when this card should show, so
    //    no extra "did 199 succeed" test is needed here. Nothing is
    //    guessed here either: this only counts and reports, it never
    //    places anybody — that is what /admin/users/unplaced is for.
    $unplacedAfterUpgrade = 0;
    // #1138 item 7: an account emptied by an erasure ("[Deleted User]") has
    //    had every membership deleted on purpose, so it matched this count
    //    and the card then blamed the migration. The same exclusion the two
    //    Users pages use (GdprEraser::emptiedAccountSql(), the one
    //    definition). An account merged into another keeps no memberships of
    //    its own either (they moved to the kept account), so it is left out
    //    too. If the merge tables cannot be read, fall back to the erased-only
    //    test: a slightly high count is the safer direction for a warning.
    $unplacedBase = 'SELECT COUNT(*) AS cnt FROM tblUsers u '
        . 'WHERE NOT EXISTS (SELECT 1 FROM tblUserSites us WHERE us.userID = u.userID) '
        . 'AND NOT ' . \Portal\Core\GdprEraser::emptiedAccountSql('u');
    // Strict mysqli reporting THROWS on a missing table, so the fallback is a catch.
    try {
        $unplacedResult = $mysqli->query($unplacedBase . ' AND NOT ' . \Portal\Core\AccountMerge::mergedAwaySql('u'));
    } catch (\Throwable $mergeTablesUnreadable) {
        unset($mergeTablesUnreadable);
        $unplacedResult = $mysqli->query($unplacedBase);
    }
    if ($unplacedResult !== false) {
        $unplacedAfterUpgrade = (int) ($unplacedResult->fetch_assoc()['cnt'] ?? 0);
    }
    // How many organisations there are, so the card's reason is true.
    $siteCountAfterUpgrade = 0;
    $siteCountResult = $mysqli->query('SELECT COUNT(*) AS cnt FROM `tblSites`');
    if ($siteCountResult !== false) {
        $siteCountAfterUpgrade = (int) ($siteCountResult->fetch_assoc()['cnt'] ?? 0);
    }

    // 🔑 #514 part 8 (the plan's section 7.1, part 7's B7): the run that
    //    applied migration 206 changed what API keys receive — events from an
    //    outside calendar set to Everyone now reach a key exactly as a
    //    signed-out visitor sees them. Counted only when THIS run applied 206
    //    successfully, by the Migrator's own key names (`filename`,
    //    `success` — #561 fixed the page to read those; the plan's first
    //    draft read `file`, which does not exist). The count is wrapped so
    //    that the upgrade page can never break over a notice: a failure here
    //    simply shows no card.
    foreach ($results as $r) {
        if (($r['filename'] ?? '') === '206_external_calendar_choices_rules_approvals.sql' && ($r['success'] ?? false) === true) {
            try {
                $apiNotice = FeedAdmin::apiUpgradeNotice($mysqli);
            } catch (\Throwable $e) {
                $apiNotice = ['calendars' => 0, 'organisations' => 0];
            }
            break;
        }
    }

    // 🪞 Mark every migration as successful → record current version and
    //    release maintenance. If any migration failed, keep maintenance
    //    on so the admin's next request still routes here.
    $allOk = true;
    foreach ($results as $r) {
        if (($r['success'] ?? false) === false) {
            $allOk = false;
            break;
        }
    }
    if ($allOk === true) {
        // ✍️ The statement that records the version is Maintenance's own.
        //    Nothing else calls it. If the database refuses, nothing is
        //    lost: with nothing waiting the portal is open all the same, and
        //    this page goes on offering the button.
        $versionRecorded = Maintenance::recordVersion($userId);
        // 🧽 The switch off, AND the words taken away. The words "Applying
        //    database migrations — please wait." were written when this run
        //    began, and setActive(false) alone left them stored: they were
        //    shown again the next time the portal closed, for an upgrade
        //    nobody had started.
        \Portal\Core\Maintenance::setActive(false, '');

        // 🧹 #622: now, and only now, start on the old activity records. The
        //    version is recorded and the portal is open again, so a request
        //    that is cut off during the cleaning leaves a finished upgrade
        //    and some records still to clean, which the page then says.
        //    Not run after a FAILED upgrade file: the portal is still closed
        //    then, and the next press runs the files again first.
        //    Nor on a press of "Finish the upgrade", when no upgrade file
        //    ran: that card says the button does two things, and it does
        //    those two. The cleaning has its own button on this page.
        if ($results !== []) {
            $cleanResult = $cleanOldRecords($userId);
        }
    } else {
        // A migration failed: the portal stays closed, as before, but no
        // longer under words that say something is being applied.
        \Portal\Core\Maintenance::setActive(true, '');
    }

    // 🔁 What the cards below go by, asked afresh now that the run is over.
    $versionBehind = Maintenance::versionIsBehind();
    $whyUnknown    = Maintenance::whyUpgradeUnknown();
    $unknownCause  = Maintenance::upgradeUnknownCause();
}

// Get all executed migrations for display.
// 🛡️ Wrapped in try/catch so a bad tblMigrations (corrupt, missing,
//    permission issue) shows the admin a useful message inline on the
//    upgrade page instead of relying on the global 500 handler. Mirrors
//    the pattern PR #170 established for the installer step-3 fix.
$executed     = [];
$executedErr  = '';
try {
    $execStmt = $mysqli->prepare(
        'SELECT filename, executedAt FROM tblMigrations ORDER BY filename ASC'
    );
    if ($execStmt !== false) {
        $execStmt->execute();
        $execResult = $execStmt->get_result();
        while ($row = $execResult->fetch_assoc()) {
            $executed[] = $row;
        }
        $execStmt->close();
    }
} catch (\mysqli_sql_exception $e) {
    $executedErr = 'Could not read executed-migrations list: ' . $e->getMessage();
}

// 🧹 #622: how many old activity records are still to be gone through. Asked
//    when the page is drawn, so it is true after a press as well as before.
//    Null when it could not be counted, and then the card says nothing about
//    a number. Not asked when the list of upgrades could not be read: the
//    database is in doubt, and this page offers no button in that state.
$oldRecordsLeft = $migrator === null ? null : ActivityLogCleaner::left($mysqli);

// 🔒 The "refuse everything" file in the three private folders: put back
//    wherever it is missing or holds no rule, every time this page is drawn. Done
//    here, after the form handling above, so that what was put back is said
//    on the page the reader actually sees (a refused form redirects, and
//    this then runs on the page it lands on). It never throws: a folder it
//    cannot write to is reported below, and the page carries on.
$privateFolders = installProtectPrivateFolders(PORTAL_ROOT);

// 🧭 Which copy of the portal this is, and how that was decided, in words.
//    The decision is start-up's (Portal\Core\Channel); nothing is decided
//    here. Only the web folder's own name is handed over, never its path.
$channelWords = defined('PORTAL_ENV_SOURCE') === true
    ? installChannelWords(
        (string) PORTAL_ENV,
        (string) PORTAL_ENV_SOURCE,
        basename((string) PORTAL_WEBROOT),
        // A `.channel` file that is there but was not understood is said to
        // be that, and not "nothing says".
        installChannelFileIgnored(PORTAL_ROOT, (string) PORTAL_ENV_SOURCE)
    )
    : null;

/** "a", "a and b", "a, b and c": a list of names as a person writes it. */
$inWords = static function (array $names): string {
    $last = array_pop($names);

    return $names === [] ? (string) $last : implode(', ', $names) . ' and ' . $last;
};

// Page metadata
$pageTitle   = 'Upgrade Portal';
$pageSection = 'admin';
// #508: a breadcrumb trail is [label => address, …] — a flat map, not a
// list of small arrays. This page used to pass the wrong shape
// ([['label' => …, 'url' => …], …]), so header.php's loop handed an ARRAY
// to htmlspecialchars() and the page died half drawn, ten error rows for
// one mistake. header.php now guards against the wrong shape too (see its
// own comment), but the fix belongs here: the trail should be right in
// the first place.
$breadcrumbs = ['Admin' => Site::url('admin'), 'Upgrade' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="container py-4">
    <h1 class="h3 mb-4">Upgrade Portal</h1>

    <?php
    // 💬 Show, once, the message a redirect left behind: a backup that failed,
    //    or a form token that had expired. It used to be stored and never
    //    shown by anything, so a refused upgrade looked exactly as if the
    //    button had done nothing. It is removed as it is read, so it does not
    //    come back on the next visit.
    $flashMsg  = is_string($_SESSION['flash_msg'] ?? null) === true ? $_SESSION['flash_msg'] : '';
    $flashType = in_array($_SESSION['flash_type'] ?? '', ['danger', 'warning', 'success', 'info'], true) === true
        ? (string) $_SESSION['flash_type']
        : 'info';
    // 🚩 Was this page reached from "the snapshot cannot be put back whole"?
    //    Then, and only then, the second button is offered (see the Pending
    //    migrations card). Read once and removed, like the message.
    $mayGoOn = ($_SESSION['upgrade_may_go_on'] ?? false) === true;
    unset($_SESSION['flash_msg'], $_SESSION['flash_type'], $_SESSION['upgrade_may_go_on']);
    ?>
    <?php if (Maintenance::databaseIsAhead() === true): ?>
        <?php // ⏩ #1192: in place of both buttons, which the message at the top of the page calls "the box below". ?>
        <div class="alert alert-danger" id="upgrade-ahead"><?php echo htmlspecialchars(Maintenance::upgradeNotice(false), ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>
    <?php if ($flashMsg !== ''): ?>
        <div class="alert alert-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <div class="row">
        <div class="col-lg-8">

            <!-- Current status -->
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h6 mb-0">Current Version</h2>
                </div>
                <div class="card-body">
                    <p class="mb-1"><strong>Portal version:</strong> <?php echo htmlspecialchars(App::version(), ENT_QUOTES, 'UTF-8'); ?></p>
                    <p class="mb-1"><strong>Executed migrations:</strong> <?php echo count($executed); ?></p>
                    <p class="mb-0"><strong>Pending migrations:</strong>
                        <?php if (count($pending) === 0): ?>
                            <span class="text-success">None — schema is up to date</span>
                        <?php else: ?>
                            <span class="text-warning"><?php echo count($pending); ?> pending</span>
                        <?php endif; ?>
                    </p>
                    <?php if ($channelWords !== null): ?>
                        <?php // 🧭 No <div> inside this one: tools/installer-selftest.php reads it up to its first closing </div>. ?>
                        <div class="mt-3 pt-3 border-top small text-break" id="upgrade-channel" data-channel-source="<?php echo htmlspecialchars((string) PORTAL_ENV_SOURCE, ENT_QUOTES, 'UTF-8'); ?>">
                            <p class="mb-1"><strong>Which copy this is:</strong>
                                This is <?php echo htmlspecialchars($channelWords['copy'] . '. ' . $channelWords['how'], ENT_QUOTES, 'UTF-8'); ?></p>
                            <?php foreach ($channelWords['advice'] as $advice): ?>
                                <p class="mb-1 text-muted"><?php echo htmlspecialchars($advice, ENT_QUOTES, 'UTF-8'); ?></p>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($privateFolders['written'] !== [] || $privateFolders['problems'] !== []): ?>
                <!-- 🔒 #499: the "refuse everything" file, put back where it was missing -->
                <div class="alert <?php echo $privateFolders['problems'] !== [] ? 'alert-warning' : 'alert-info'; ?> small" id="upgrade-private-folders">
                    <?php if ($privateFolders['written'] !== []): ?>
                        <strong>A missing safety file has been put back.</strong>
                        The file that tells the web server to refuse every request for anything inside was missing, or held no rule, in
                        <?php echo htmlspecialchars($inWords($privateFolders['written']), ENT_QUOTES, 'UTF-8'); ?>.
                        It is there again now. It matters only if the website&rsquo;s address is ever pointed at the folder that holds
                        <code>_core</code>, and it works on Apache web servers only.
                    <?php endif; ?>
                    <?php if ($privateFolders['problems'] !== []): ?>
                        <strong>A safety file could not be put back:</strong>
                        <?php echo htmlspecialchars(implode('; ', $privateFolders['problems']), ENT_QUOTES, 'UTF-8'); ?>.
                        What to do: in the hosting panel&rsquo;s file manager, check that the folder exists beside <code>_core</code> and that the
                        website may write to it, then open this page again.
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($versionRecorded === true): ?>
                <!-- ✍️ #499: this press recorded the version, which is what ends an upgrade -->
                <div class="alert alert-success" id="upgrade-version-recorded">
                    <strong>The upgrade is finished.</strong> The database is now recorded at version
                    <?php echo htmlspecialchars(App::version(), ENT_QUOTES, 'UTF-8'); ?>, the same as the portal&rsquo;s files.
                </div>
            <?php endif; ?>

            <?php if ($whyUnknown !== ''): ?>
                <!-- ❓ #499: the portal, or this page, could not tell whether an upgrade is waiting. The advice goes by the cause. -->
                <div class="alert alert-warning" id="upgrade-cannot-tell" data-cause="<?php echo htmlspecialchars($unknownCause, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php if ($versionBehind === true): ?>
                        <strong>The portal is closed to everybody else, because it could not tell whether a database upgrade is waiting.</strong>
                    <?php else: ?>
                        <strong>This page could not tell whether a database upgrade is waiting.</strong>
                    <?php endif; ?>
                    When this page was opened, <?php echo htmlspecialchars($whyUnknown, ENT_QUOTES, 'UTF-8'); ?>.
                    <?php if ($versionBehind === true): ?>
                        The portal&rsquo;s files are newer than what the database has recorded (a newer version, or newer upgrade files), so to be safe it stays closed until it can tell.
                    <?php endif; ?>
                    <?php
                    // 💬 WHAT TO DO, BY CAUSE. There was one piece of advice for
                    //    every cause, the one for a missing folder: somebody
                    //    whose TABLE was missing was told to unpack the package
                    //    again, which changes nothing for them.
                    ?>
                    <?php if ($unknownCause === 'table-missing'): ?>
                        <span id="upgrade-advice">What to do: nothing is wrong with the portal&rsquo;s files. The table was missing from the database, and this
                        page has just made it again, empty, so every database upgrade now counts as waiting. Press the button below: it takes a
                        snapshot first and then runs them all again, in order, which each of them is written to allow. If you know the table went
                        missing because the database was put back from an incomplete backup, put a complete one back instead.</span>
                    <?php elseif ($unknownCause === 'table-unreadable'): ?>
                        <span id="upgrade-advice">What to do: nothing is wrong with the portal&rsquo;s files, and no button is offered here, because
                        none could put this right. In the hosting panel, check that the portal&rsquo;s database user still has full rights to its
                        database. If it has, the table itself is damaged: put the table <code>tblMigrations</code> back from a backup of the
                        database. Then open this page again.</span>
                    <?php else: ?>
                        <span id="upgrade-advice">What to do: in the hosting panel&rsquo;s file manager, check that the folder <code>_sql</code> is beside
                        <code>_core</code> and holds the numbered files from the package (unpack the package again if it does not), then open this
                        page again. No button is offered until then.</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($ranWithoutWayBack !== ''): ?>
                <!-- 🚩 This run went ahead although its snapshot cannot be put back whole -->
                <div class="alert alert-warning" id="upgrade-without-way-back"><?php echo htmlspecialchars($ranWithoutWayBack, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>

            <!-- Migration results (if just ran) -->
            <?php if ($ranMigrations === true && count($results) > 0): ?>
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h6 mb-0">Migration Results</h2>
                    </div>
                    <div class="card-body p-0">
                        <table class="table table-sm mb-0">
                            <thead>
                                <tr><th>Migration</th><th>Status</th><th>Details</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($results as $r): ?>
                                    <?php
                                    // 🐛 #561: Portal\Core\Migrator::runOne()/runAll() return each row
                                    //    with the keys "filename", "success" and "error" — never "file"
                                    //    or "message". This used to read $r['file'] / $r['message'],
                                    //    which do not exist, so htmlspecialchars() was handed null for
                                    //    the file column and PHP's strict_types=1 threw a TypeError on
                                    //    the first row of every upgrade that ran anything. The page had
                                    //    already drawn its top part, so the administrator saw that, then
                                    //    the portal's "Something Went Wrong" page inside the results
                                    //    table, and nothing below it: no result rows, no #533 card, no
                                    //    history. The Details column would have shown nothing anyway,
                                    //    since 'message' was never set. As of 25 September 2026 the
                                    //    main and alpha branches still read the same two wrong keys,
                                    //    but there the page never gets this far: it stops earlier, at
                                    //    the breadcrumb trail (#508, fixed alongside this on
                                    //    claude/alpha-wip). The two fixes have to be released together:
                                    //    without #508's the page still dies at the trail, and #508's
                                    //    alone would only move the crash down to this table. See web/_core/Migrator.php ~215-372;
                                    //    web/_apps/admin/migrations/index.php already read the correct
                                    //    keys, so only this page had the fault.
                                    ?>
                                    <tr>
                                        <td><code><?php echo htmlspecialchars($r['filename'], ENT_QUOTES, 'UTF-8'); ?></code></td>
                                        <td>
                                            <?php if ($r['success'] === true): ?>
                                                <span class="badge bg-success">OK</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger">Failed</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-muted small"><?php echo htmlspecialchars($r['error'] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 🔐 #497: what the repair of stored secrets did. Names only: a
                 value must never be printed on this page, in any state. -->
            <?php if ($ranMigrations === true && is_array($secretRepair) === true): ?>
                <?php
                $secretNames = static function (array $names): string {
                    $out = '';
                    foreach ($names as $name) {
                        $out .= '<code class="me-2 text-break">' . htmlspecialchars((string) $name, ENT_QUOTES, 'UTF-8') . '</code>';
                    }
                    return $out;
                };
                $secretsNeedAction = $secretRepair['couldNotRun'] === true || $secretRepair['keyFileMissing'] === true
                    || $secretRepair['leftReadable'] !== [] || $secretRepair['cannotBeRead'] !== [] || $secretRepair['changedMeanwhile'] !== [];
                ?>
                <div class="card mb-4 <?php echo $secretsNeedAction === true ? 'border-warning' : ''; ?>" id="upgrade-secrets">
                    <div class="card-header <?php echo $secretsNeedAction === true ? 'bg-warning-subtle' : ''; ?>">
                        <h2 class="h6 mb-0">Stored secrets</h2>
                    </div>
                    <div class="card-body">
                        <?php if ($secretRepair['couldNotRun'] === true): ?>
                            <p class="mb-0" data-secrets="could-not-run">
                                The stored secrets could not be checked, because the settings could not be read. Nothing was
                                changed. Open Settings: it names any secret that needs entering again.
                            </p>
                        <?php else: ?>
                            <?php if ($secretRepair['keyFileMissing'] === true): ?>
                                <p class="mb-2" data-secrets="key-file-missing">
                                    <strong>No secret was encrypted, and nothing was changed, because the portal's key file is missing, is empty or cannot be read</strong>
                                    (<code>enc.key</code>, in the <code>_auth_keys</code> folder). Put that file back from your backup.
                                    <?php if ($secretRepair['unchecked'] > 0): ?>
                                        <?php echo (int) $secretRepair['unchecked']; ?> stored
                                        secret<?php echo $secretRepair['unchecked'] === 1 ? '' : 's'; ?> could not be checked without it.
                                    <?php endif; ?>
                                </p>
                            <?php endif; ?>

                            <?php if ($secretRepair['encrypted'] !== []): ?>
                                <p class="mb-1" data-secrets="encrypted">
                                    <strong><?php echo count($secretRepair['encrypted']); ?>
                                    secret<?php echo count($secretRepair['encrypted']) === 1 ? ' was' : 's were'; ?> stored as readable text
                                    and <?php echo count($secretRepair['encrypted']) === 1 ? 'is' : 'are'; ?> now stored encrypted.</strong>
                                    <?php echo count($secretRepair['encrypted']) === 1 ? 'It is the same secret' : 'They are the same secrets'; ?>:
                                    nothing that uses <?php echo count($secretRepair['encrypted']) === 1 ? 'it' : 'them'; ?> has changed.
                                </p>
                                <p class="mb-3"><?php echo $secretNames($secretRepair['encrypted']); ?></p>
                            <?php endif; ?>

                            <?php if ($secretRepair['leftReadable'] !== []): ?>
                                <p class="mb-1" data-secrets="left-readable">
                                    <strong><?php echo count($secretRepair['leftReadable']); ?>
                                    secret<?php echo count($secretRepair['leftReadable']) === 1 ? ' is' : 's are'; ?> still stored as readable text.</strong>
                                    <?php echo $secretRepair['keyFileMissing'] === true
                                        ? 'With no usable key file, none could be encrypted.'
                                        : 'The portal could not store the encrypted form, so each was left exactly as it was.'; ?>
                                    <?php echo count($secretRepair['leftReadable']) === 1 ? 'It still works' : 'They still work'; ?>.
                                    Enter each one again on the Settings page to store it encrypted.
                                </p>
                                <p class="mb-3"><?php echo $secretNames($secretRepair['leftReadable']); ?></p>
                            <?php endif; ?>

                            <?php if ($secretRepair['cannotBeRead'] !== []): ?>
                                <p class="mb-1" data-secrets="cannot-be-read">
                                    <strong><?php echo count($secretRepair['cannotBeRead']); ?>
                                    secret<?php echo count($secretRepair['cannotBeRead']) === 1 ? ' looks' : 's look'; ?> encrypted, but the
                                    portal's key file does not open <?php echo count($secretRepair['cannotBeRead']) === 1 ? 'it' : 'them'; ?>.</strong>
                                    <?php echo count($secretRepair['cannotBeRead']) === 1 ? 'It was' : 'Each was'; ?> left exactly as it was.
                                    If it was encrypted with a different key file, whatever uses it will not work. Enter each one
                                    again on the Settings page.
                                </p>
                                <p class="mb-3"><?php echo $secretNames($secretRepair['cannotBeRead']); ?></p>
                            <?php endif; ?>

                            <?php if ($secretRepair['changedMeanwhile'] !== []): ?>
                                <p class="mb-1" data-secrets="changed-meanwhile">
                                    <strong><?php echo count($secretRepair['changedMeanwhile']); ?>
                                    secret<?php echo count($secretRepair['changedMeanwhile']) === 1 ? ' was' : 's were'; ?> changed by somebody
                                    while the upgrade was running</strong>, and so
                                    <?php echo count($secretRepair['changedMeanwhile']) === 1 ? 'was' : 'were'; ?> left alone. Open Settings to see
                                    whether <?php echo count($secretRepair['changedMeanwhile']) === 1 ? 'it needs' : 'they need'; ?> entering again.
                                </p>
                                <p class="mb-3"><?php echo $secretNames($secretRepair['changedMeanwhile']); ?></p>
                            <?php endif; ?>

                            <?php if ($secretRepair['keyFileMissing'] === false): ?>
                                <p class="mb-0 text-muted small" data-secrets="already">
                                    <?php echo (int) $secretRepair['alreadyProtected']; ?> stored
                                    secret<?php echo $secretRepair['alreadyProtected'] === 1 ? ' was' : 's were'; ?> already encrypted
                                    and <?php echo $secretRepair['alreadyProtected'] === 1 ? 'was' : 'were'; ?> not touched.
                                    <?php if ($secretsNeedAction === false && $secretRepair['encrypted'] === []): ?>
                                        Nothing needed doing.
                                    <?php endif; ?>
                                </p>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- #533: accounts left for a global administrator to place by hand -->
            <?php if ($ranMigrations === true && $unplacedAfterUpgrade > 0): ?>
                <div class="card mb-4 border-warning">
                    <div class="card-header bg-warning-subtle">
                        <h2 class="h6 mb-0">Accounts with no organisation</h2>
                    </div>
                    <div class="card-body">
                        <p class="mb-2">
                            <?php echo (int) $unplacedAfterUpgrade; ?> account<?php echo $unplacedAfterUpgrade !== 1 ? 's' : ''; ?>
                            still belong<?php echo $unplacedAfterUpgrade === 1 ? 's' : ''; ?> to no organisation.
                            <?php if ($siteCountAfterUpgrade > 1): ?>
                                Nothing was guessed: this portal has more than one organisation, so this migration could not
                                safely decide which one each account belongs to.
                            <?php else: ?>
                                <?php // #1138 item 7: NOT "nobody can open them" — with the default one-organisation set-up an
                                      //   account with no membership still signs in. What is true is what Admin, Users, "Accounts
                                      //   with no organisation" says: no administrator sees them, calendar links fail. ?>
                                No organisation's administrator can see <?php echo $unplacedAfterUpgrade === 1 ? 'it' : 'them'; ?> on the Users page,
                                and <?php echo $unplacedAfterUpgrade === 1 ? 'its' : 'their'; ?> calendar subscription stops working, until
                                <?php echo $unplacedAfterUpgrade === 1 ? 'it is' : 'they are'; ?> placed.
                                A likely reason is that somebody was removed from the organisation.
                            <?php endif; ?>
                        </p>
                        <a href="<?php echo htmlspecialchars(Site::url('admin/users/unplaced'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm btn-warning">
                            Place them
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 🔑 #514 part 8: outside calendars that now send their public events to API keys -->
            <?php if ($ranMigrations === true && $apiNotice['calendars'] > 0): ?>
                <div class="card mb-4 border-info" id="upgrade-api-notice">
                    <div class="card-header bg-info-subtle">
                        <h2 class="h6 mb-0">Outside calendars and API keys</h2>
                    </div>
                    <div class="card-body">
                        <p class="mb-2">
                            <?php echo $apiNotice['calendars'] === 1
                                ? '1 outside calendar now sends its public events to API keys.'
                                : (int) $apiNotice['calendars'] . ' outside calendars now send their public events to API keys.'; ?>
                            If you have given a key to a website and do not want that, tick 'Don't show via API' on each calendar.
                            <?php if ($apiNotice['organisations'] > 1): ?>
                                These calendars belong to <?php echo (int) $apiNotice['organisations']; ?> organisations; open Outside calendars in each one.
                            <?php endif; ?>
                        </p>
                        <a href="<?php echo htmlspecialchars(Site::url('admin/calendar/feeds'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm btn-info">
                            Open Outside calendars
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 🧹 #622: old activity records: what this press cleaned, how many are left, and the button -->
            <?php if ($cleanResult !== null || ($oldRecordsLeft !== null && $oldRecordsLeft > 0)): ?>
                <div class="card mb-4 <?php echo ($oldRecordsLeft ?? 0) > 0 ? 'border-warning' : ''; ?>" id="upgrade-old-records" data-left="<?php echo $oldRecordsLeft === null ? '' : (int) $oldRecordsLeft; ?>">
                    <div class="card-header <?php echo ($oldRecordsLeft ?? 0) > 0 ? 'bg-warning-subtle' : ''; ?>">
                        <h2 class="h6 mb-0">Old activity records</h2>
                    </div>
                    <div class="card-body">
                        <?php if ($cleanResult !== null): ?>
                            <p class="mb-2" id="upgrade-old-records-result"><?php echo htmlspecialchars(ActivityLogCleaner::inWords($cleanResult), ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php endif; ?>
                        <?php if (($oldRecordsLeft ?? 0) > 0): ?>
                            <p class="mb-2" id="upgrade-old-records-left">
                                <strong><?php echo number_format((int) $oldRecordsLeft); ?> activity
                                record<?php echo $oldRecordsLeft === 1 ? ' is' : 's are'; ?> still to be gone through.</strong>
                                Going through them does two things, a few thousand records at a time. The older job (#622): every record
                                used to keep the browser session&rsquo;s identifier and a copy of the whole session, and each identifier is
                                replaced with a fingerprint that is no use for signing in while each copy is removed. The newer one (#626):
                                each record is given the account it belongs to, which until now was kept only inside those session details
                                &mdash; so that erasing somebody really reaches all of their records, and so that their own data download and
                                the &ldquo;filter by person&rdquo; list stop missing their sign-ins.
                            </p>
                            <p class="mb-2" id="upgrade-old-records-meanwhile">
                                <strong>What is true until none are left:</strong> every record the portal writes now is already safe.
                                <?php if (count($pending) === 0): ?>
                                    The two-step backup codes made before this version are already gone.
                                <?php endif; ?>
                                <strong>What is still waiting depends on how long this installation has been running.</strong> A record
                                written before the earlier version holds what it held: a session identifier, which may still be in use, and for
                                some accounts an authenticator key in readable text &mdash; that one is urgent. A record written since then
                                holds nothing unsafe, but does not yet say whose it is, which means <strong>erasing that person would not
                                reach it</strong>. Either way the job is the same and it is worth finishing.
                                <?php if (count($pending) === 0): ?>
                                    The portal stays open while it is done.
                                <?php endif; ?>
                            </p>
                            <?php if (count($pending) === 0 && $whyUnknown === ''): ?>
                                <form method="post" id="upgrade-old-records-form">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="clean_old_records" value="1">
                                    <button type="submit" class="btn btn-warning">Clean the old records</button>
                                    <span class="text-muted small ms-2">Each press works for about 20 seconds and keeps what it has done. Press again until none are left.</span>
                                </form>
                            <?php elseif (count($pending) > 0): ?>
                                <p class="mb-0 text-muted small">The upgrade button below deletes the old backup codes and then starts this cleaning.</p>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Pending migrations -->
            <?php if (Maintenance::databaseIsAhead() === true): ?>
                <?php // ⏩ #1192: nothing to press. The box at the top of the page says why. ?>
            <?php elseif (count($pending) > 0): ?>
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h6 mb-0">Pending Migrations</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-muted">The following migrations will be executed in order:</p>
                        <ol class="mb-3">
                            <?php foreach ($pending as $p): ?>
                                <li><code><?php echo htmlspecialchars($p, ENT_QUOTES, 'UTF-8'); ?></code></li>
                            <?php endforeach; ?>
                        </ol>

                        <div class="alert alert-warning">
                            <strong>Important:</strong> Back up your database before running migrations.
                            Migrations cannot be automatically rolled back.
                        </div>

                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="btn btn-warning">
                                Run <?php echo count($pending); ?> Pending Migration<?php echo count($pending) > 1 ? 's' : ''; ?>
                            </button>
                        </form>

                        <?php if ($mayGoOn === true): ?>
                            <?php // 🚩 Offered only straight after the refusal above, and worded so that nobody presses it by habit. ?>
                            <form method="post" class="mt-3" id="upgrade-go-on-anyway" data-confirm="Run the upgrade WITHOUT a way back? The snapshot the portal has just taken cannot be put back whole, so if a migration goes wrong the portal will not be able to undo it. Only go on if you have another backup of the database that you trust." data-confirm-destructive="true" data-confirm-confirm-label="Upgrade without a way back">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="go_on_without_way_back" value="1">
                                <button type="submit" class="btn btn-outline-danger btn-sm">
                                    Upgrade anyway, without a way back
                                </button>
                                <span class="text-muted small ms-2">Only if you have another backup of the database that you trust.</span>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php elseif ($versionBehind === true && $whyUnknown === ''): ?>
                <?php // ✍️ #499: nothing waiting, but the version is behind. The same form as above; see the top of this file. ?>
                <div class="card mb-4" id="upgrade-finish">
                    <div class="card-header">
                        <h2 class="h6 mb-0">Finish the upgrade</h2>
                    </div>
                    <div class="card-body">
                        <?php // 💬 The sentence has one home, Maintenance::upgradeNotice(); the health page shows the same one. ?>
                        <p id="upgrade-notice"><?php echo htmlspecialchars(Maintenance::upgradeNotice(false), ENT_QUOTES, 'UTF-8'); ?></p>
                        <p>
                            No database upgrade will run, so the button takes no snapshot. It does two things. It stores encrypted
                            any saved password or key that is still kept as readable text (the secret itself stays the same, and the
                            page then names each one). And it records the new version, which is what stops the asking.
                        </p>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="btn btn-warning">Finish the upgrade</button>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Executed migrations history -->
            <div class="card">
                <div class="card-header">
                    <h2 class="h6 mb-0">Migration History</h2>
                </div>
                <div class="card-body p-0">
                    <?php if ($executedErr !== ''): ?>
                        <div class="alert alert-danger m-3 mb-0">
                            <?php echo htmlspecialchars($executedErr, ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    <?php elseif (count($executed) === 0): ?>
                        <p class="text-muted p-3 mb-0">No migrations have been executed yet.</p>
                    <?php else: ?>
                        <table class="table table-sm table-striped mb-0">
                            <thead>
                                <tr><th>#</th><th>Filename</th><th>Executed At</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($executed as $i => $m): ?>
                                    <tr>
                                        <td><?php echo $i + 1; ?></td>
                                        <td><code><?php echo htmlspecialchars($m['filename'], ENT_QUOTES, 'UTF-8'); ?></code></td>
                                        <td class="text-muted"><?php echo htmlspecialchars($m['executedAt'] . ' UTC', ENT_QUOTES, 'UTF-8'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>

        </div>

        <!-- Sidebar -->
        <div class="col-lg-4">
            <div class="card">
                <div class="card-header">
                    <h2 class="h6 mb-0">Upgrade Guide</h2>
                </div>
                <div class="card-body">
                    <ol class="small">
                        <li class="mb-2"><strong>Back up</strong> your database before upgrading</li>
                        <li class="mb-2"><strong>Unpack</strong> the new package over the old one on your server, as the installation guide (<code>INSTALL.md</code>) describes under &ldquo;Upgrading to a newer package&rdquo;</li>
                        <li class="mb-2"><strong>Run migrations</strong> using this page</li>
                        <li class="mb-2"><strong>Verify</strong> the portal is working correctly</li>
                        <li><strong>Clear</strong> your browser cache if styles look wrong</li>
                    </ol>

                    <hr>

                    <p class="small text-muted mb-1"><strong>Upgrade process:</strong></p>
                    <p class="small text-muted">
                        SQL migrations are numbered sequentially (000, 001, ...).
                        Each migration runs once and is recorded in tblMigrations.
                        The full_schema.sql file is for fresh installs only &mdash;
                        upgrades always use incremental migrations.
                    </p>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
