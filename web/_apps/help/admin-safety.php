<?php
// Path: apps/help/admin-safety.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Keeping the Portal Safe
 * -----------------------------------------------------------------------------
 * Administrator guide: backups and restoring, upgrading, scheduled jobs, health pages, the activity and error logs, and the emergency shutdown.
 * Written for administrators, in ordinary words. A section is drawn only while
 * the app it describes is switched on for this portal. Every sentence describes
 * what the pages do; if a page changes, change the matching sentence here in the
 * same commit. Shown to administrators only (see the gate below).
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$pageTitle   = 'Help - Keeping the Portal Safe';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'Keeping the Portal Safe' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🪞 These guides describe administrator screens, so a member who opens the address
//    is pointed at the everyday guides instead. (The screens themselves refuse
//    non-administrators too: this is courtesy, not the lock.)
if (App::isAdmin() === false): ?>
    <div class="alert alert-info">
        This guide is for portal administrators. The <a href="<?php echo htmlspecialchars(Site::url('help/getting-started'), ENT_QUOTES, 'UTF-8'); ?>">Getting Started guide</a> is the right page for you.
    </div>
<?php
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
    return;
endif;

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    // every section here is always drawn
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-life-ring me-2"></i>Keeping the Portal Safe</h1>
        <p class="text-secondary mb-0">Backups, upgrades, scheduled jobs, the emergency shutdown button, and how to tell whether everything is healthy.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#health" class="badge text-bg-secondary text-decoration-none">Is everything all right?</a>
            <a href="#activity" class="badge text-bg-secondary text-decoration-none">The activity log</a>
            <a href="#jobs" class="badge text-bg-secondary text-decoration-none">Scheduled jobs</a>
            <a href="#backups" class="badge text-bg-secondary text-decoration-none">Backups and putting them back</a>
            <a href="#upgrades" class="badge text-bg-secondary text-decoration-none">Upgrading the portal</a>
            <a href="#emergency" class="badge text-bg-secondary text-decoration-none">Emergency shutdown</a>
        </div>
    </div>
</div>

<section id="health" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-heart-pulse me-2 text-primary"></i>Is everything all right?</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator can look. Some pages here (backups, upgrades, scheduled jobs, emergency shutdown) are for a global administrator only.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Four pages tell you how the portal is doing. Look at them from time to time, and especially after an upgrade.</p>
    <h3 class="h5 mt-4">Where to look</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/maintenance/health'), ENT_QUOTES, 'UTF-8'); ?>">Health</a></strong><p class="mb-0 small text-secondary">Live checks of the database, disk space, backups, errors, e-mail, sessions and database upgrades. It also gives you an address to point a free monitoring service (such as Uptime Robot or healthchecks.io) at, so you are told if the portal stops answering.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/check'), ENT_QUOTES, 'UTF-8'); ?>">Check this portal</a></strong><p class="mb-0 small text-secondary">Looks for the quiet kind of fault: a menu link with nothing behind it, a setting stored twice, a help guide nobody can reach. It changes nothing, and each finding says what to do. "Nothing needing attention" does not mean the portal is perfect, only that none of the things it knows to look for is wrong.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/errors'), ENT_QUOTES, 'UTF-8'); ?>">Error log</a></strong><p class="mb-0 small text-secondary">Faults the portal recorded, which you can filter by platform, severity and whether they are resolved. Mark one "Resolved" when dealt with.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/system-info'), ENT_QUOTES, 'UTF-8'); ?>">Server information</a></strong><p class="mb-0 small text-secondary">Which versions of PHP and the database the server runs, and whether each is still looked after by its makers. It also warns if either is older than a release that fixed a known security problem: the wording is always "ask your hosting company", because a version number cannot tell a patched build from an unpatched one.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The dashboard shows the most important warnings on its first screen, with a "Needs a look" label that links to Server information.</li>
    </ul>
</section>

<section id="activity" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-clipboard-list me-2 text-primary"></i>The activity log</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A record of who did what, and when: sign-ins, changes, refusals and so on. It is how you find out what happened.</p>
    <h3 class="h5 mt-4">How to use it</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/activity'), ENT_QUOTES, 'UTF-8'); ?>">Admin, History</a> (the activity log)</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Filter by type of activity or by person, and press "Filter"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press a line to see it in full</strong><p class="mb-0 small text-secondary">You see the time, the type, the person (or "System"), the description and the network address it came from.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Export the log as a spreadsheet from the same page if you need to keep or share it</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Most lines are fixed words and numbers, and name people by account number, not by what they typed.</li>
        <li>How long it is kept is set under Retention (see <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-privacy'), ENT_QUOTES, 'UTF-8'); ?>">Privacy, Keeping Data and Erasure</a>).</li>
    </ul>
</section>

<section id="jobs" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-clock me-2 text-primary"></i>Scheduled jobs</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Some of the portal's work has to be started on a timer from outside: sending queued e-mail, backing up, clearing out old records, event reminders, importing outside calendars. Your hosting company's control panel does the starting (it is usually called "Cron jobs" or "Scheduled tasks"). A job refuses to run until it has a token, a long random password that only your scheduler knows.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>The portal must know its own web address, or it cannot write the lines for you. If it does not, the page says so.</li>
    </ul>
    <h3 class="h5 mt-4">How to set them up</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/scheduled-jobs'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Scheduled jobs</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Make all missing tokens"</strong><p class="mb-0 small text-secondary">You are shown the tokens and the lines to paste once, so have your hosting panel open. Tokens already made are left alone.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Paste each line into your hosting company's scheduler, with the how-often it suggests</strong><p class="mb-0 small text-secondary">Each row says what stops if the job does not run, how often to call it and when it counts as stopped.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Come back later: the page shows when each job last ran</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to replace a token</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press "Replace this token" on the job's row</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Tick "I will update my scheduler" and confirm</strong><p class="mb-0 small text-secondary">The old token stops working at once, so the job will not run until you paste the new line in.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A job whose app is switched off, with none of its work waiting, can be left out for now: the page says so.</li>
        <li>A job with no run recorded yet is shown as "nothing known yet", not as a fault.</li>
        <li>A job that has not run for longer than it should is flagged, each with its own allowance (the mail queue after about quarter of an hour, a once-a-day job after about a day and a half).</li>
        <li>Backups are taken only if the daily backup job is set up (see below).</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Token cannot be read"</strong> - The portal's key file changed. Replace the token.</li>
        <li><strong>A job shows "stopped"</strong> - Open your hosting panel and check the line is still there, still has the right token and the right address.</li>
    </ul>
</section>

<section id="backups" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-floppy-disk me-2 text-primary"></i>Backups and putting them back</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators only. A backup holds every organisation on the installation, so one organisation's administrator cannot take, restore or delete one.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A backup (the page calls it a snapshot) is a copy of the whole database, kept on the server in a private folder. It is what you use if something is deleted or goes wrong.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li><strong>Every snapshot lives on this server.</strong> If your hosting account is lost, they go with it. Download a copy and keep it somewhere else.</li>
        <li>A backup file holds every name, address, telephone number, giving record and care note. It is always encrypted, with a key you choose; the key is not stored anywhere, so if you lose it the file cannot be opened by anybody. Keep the key separately from the file.</li>
    </ul>
    <h3 class="h5 mt-4">How to take a backup now</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/maintenance/backup'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Maintenance, Backups</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Run snapshot now"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "Check this snapshot" on it</strong><p class="mb-0 small text-secondary">That rehearses a whole restore and changes nothing. A backup you have never tested is a hope, not a backup.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to have it done every day</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Set up the daily backup job on <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/scheduled-jobs'), ENT_QUOTES, 'UTF-8'); ?>">Scheduled jobs</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>On the Backups page choose "How often" and "How many to keep" and press "Save schedule"</strong><p class="mb-0 small text-secondary">How often a backup is really taken is decided here, not by how often the scheduler calls. Older ones are removed; imported backups are never removed.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to keep a copy somewhere else</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>In "Download a copy to keep" choose the snapshot</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Choose how to protect it: a key you choose (recommended), or a key you choose and this installation's key file</strong><p class="mb-0 small text-secondary">Including the key file makes the file useless to anybody who does not also have that file, and useless to you if this server is gone. Choose it only if you keep the key file elsewhere too.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Type the key twice and press "Pack and download"</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to put a backup back (restore)</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Read <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/disaster-recovery'), ENT_QUOTES, 'UTF-8'); ?>">Disaster Recovery</a> first, and run "Check this snapshot" on the backup you mean to use</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Restore ALL tables" for a whole-database restore, or use the per-table restore for one table</strong><p class="mb-0 small text-secondary">A restore of one table empties it and writes its rows again. A few tables can only be put back by "Restore ALL tables", because each records something the rest of the database has moved on from.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Afterwards, read the result</strong><p class="mb-0 small text-secondary">A whole restore signs out every account. An account that is not in the backup, or is switched off in it, cannot sign in again until that is put right. The page keeps this note for seven days, and the activity log records it.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>After a restore the page may show "Rows being kept for you": rows the restore could not put back, held so they are not lost. You can put them back or discard them. Nothing removes them on a timer.</li>
        <li>You can also import a backup file taken elsewhere ("Import a backup file").</li>
        <li>There is an optional copy sent automatically to another place (<a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/maintenance/offsite-backup'), ENT_QUOTES, 'UTF-8'); ?>">Off-site backup</a>). It needs a command line on the server and a script set up by hand, so on ordinary shared hosting it will not be possible; the page says so. Download by hand instead.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"This page is for a global administrator only"</strong> - Ask the person who runs the whole installation.</li>
        <li><strong>A restored portal will not let somebody in</strong> - They are not in the backup or are switched off in it. Fix the account on Admin, Users.</li>
    </ul>
</section>

<section id="upgrades" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-arrow-up-from-bracket me-2 text-primary"></i>Upgrading the portal</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators only.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A new version of the portal is installed by copying new files to your hosting. The database then needs to be brought up to date to match. That second part is the "upgrade".</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Follow the instructions that came with the new version (INSTALL.md in the download) to copy the files. Do not skip the backup step: take a snapshot first (see above).</li>
    </ul>
    <h3 class="h5 mt-4">How to finish an upgrade</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/upgrade'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Upgrade</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Read what is waiting</strong><p class="mb-0 small text-secondary">It shows the portal's version, the database upgrades already done and any pending.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press the button</strong><p class="mb-0 small text-secondary">If any database upgrade is waiting, the page takes a snapshot first, so there is a way back, and then runs them in order. It then encrypts any saved secret still held as readable text, and records the new version. That recording is what ends the upgrade.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Check the results list: each upgrade says whether it was applied, and a failed one says why</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>While a database upgrade is really waiting, ordinary members see a holding page. It reopens when you finish.</li>
        <li>If the files are newer than the database in a way the page cannot judge, it stays closed to be safe and tells you what to check. That is an upgrade page message, not a fault in your files.</li>
        <li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/migrations'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Migrations</a> shows every database upgrade and can run pending ones, but it does not take the snapshot, encrypt secrets or record the version. Use Upgrade, not this page, to finish an upgrade.</li>
        <li>The release notes for each version are at <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/release-notes'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Release notes</a>.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>Upgrade says it cannot tell whether an upgrade is waiting</strong> - The page names the cause and what to do. Most often the upgrade list table is missing or the database user lost rights.</li>
    </ul>
</section>

<section id="emergency" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-triangle-exclamation me-2 text-primary"></i>Emergency shutdown</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators only.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A big red button for when the portal must stop answering now: a security incident, a flaw being used against you, or anything where letting people in is the bigger risk. It uses the same "closed" page as an upgrade.</p>
    <p class="small text-secondary">Two smaller tools sit beside it, also for global administrators: <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/maintenance/sign-everyone-out'), ENT_QUOTES, 'UTF-8'); ?>">Sign everybody out</a> (ends every sign-in, yours included, and nothing else) and <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/maintenance/force-new-passwords'), ENT_QUOTES, 'UTF-8'); ?>">New passwords for everybody</a> (everybody who signs in with a password must choose a new one; passkey, Microsoft and Google sign-ins are not affected, and your own password is left alone).</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>It buys time. It does not clean up. It cannot stop code that is already running, and it does not remove anything planted on the server.</li>
        <li>Everyone is shut out except global administrators, who can still sign in. No e-mail or text message is sent. API keys, the public website's feeds and every scheduled-job address are answered with "unavailable". Every sign-in is ended, yours included, so you sign in again afterwards.</li>
    </ul>
    <h3 class="h5 mt-4">How to shut the portal down</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/maintenance/emergency'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Emergency shutdown</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Tick "First take a copy of the database" (recommended)</strong><p class="mb-0 small text-secondary">It can take a minute. You can also tick the option to take a copy of the installation's files (a zip kept on the server; it leaves out the encryption keys and the backups folder).</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Type SHUT DOWN to confirm and press "Take the portal offline now"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>If a copy fails, the portal stays offline and the page says so</strong><p class="mb-0 small text-secondary">The order is: close first, then copy, then end sign-ins.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">The other way, when you cannot reach the page</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Create an empty file named <code>.offline</code> beside the <code>_core</code> folder on the server</strong><p class="mb-0 small text-secondary">Through your hosting company's file manager or SFTP. It needs no database and no sign-in. It does not end sign-ins; use the button too if you need that.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to bring the portal back</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Delete the <code>.offline</code> file</strong><p class="mb-0 small text-secondary">The page that tells you the portal is offline also tells you this. The page cannot do it for you, on purpose.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Then sign in as a global administrator and check Health, the error log and the activity log before you tell people it is back</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Only global administrators can sign in while it is on.</li>
        <li>Do not use it for an ordinary upgrade; use the Upgrade page.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>I deleted the file and the portal is still closed</strong> - Maintenance mode may be on (Admin, Settings), or a database upgrade may be waiting: open Admin, Upgrade.</li>
    </ul>
</section>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Related guides</h6>
        <ul class="mb-2 small"><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/disaster-recovery'), ENT_QUOTES, 'UTF-8'); ?>">Disaster Recovery</a> (what to do if something goes badly wrong)</li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-integrations'), ENT_QUOTES, 'UTF-8'); ?>">Connecting Other Services</a> (e-mail, which the mail queue job uses)</li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-privacy'), ENT_QUOTES, 'UTF-8'); ?>">Privacy, Keeping Data and Erasure</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-first-steps'), ENT_QUOTES, 'UTF-8'); ?>">Admin First Steps</a></li></ul>
        <p class="mb-0 small text-secondary">Still stuck? See <a href="<?php echo htmlspecialchars(Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
