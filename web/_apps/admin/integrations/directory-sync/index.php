<?php
// Path: _apps/admin/integrations/directory-sync/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Directory sync: compare your accounts with Microsoft Entra ID 🗂️
 * -----------------------------------------------------------------------------
 * Where an administrator reads the plain-English guide (how to let the portal
 * READ the company's people list), chooses off / preview / on, sets the most
 * people one run may switch off, sees what the last run did, and presses
 * "Run now". Everything that decides is in `Portal\Core\DirectorySync`; this
 * page only draws it. Saving is `save.php`, the run is `run.php`.
 *
 * The directory is Microsoft Entra ID or Google Workspace, ONE per organisation
 * (D-260). A run can be started here by hand, and also runs by itself every night
 * (the scheduled job `cron/directory-sync`) unless this organisation unticks that.
 * Mode and cap are THIS organisation's own (`tblDirectorySync`), never merged.
 * No address from the company's directory is shown here: those appear only in
 * the answer to "Run now".
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\DirectorySync;
use Portal\Core\InstallationSettings;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$db      = App::db();
$siteId  = Site::id();
$state   = DirectorySync::stateFor($db, $siteId);
$mode    = $state['mode'];
$provider = $state['provider'];
$isGoogle = $provider === DirectorySync::PROVIDER_GOOGLE;
$who      = DirectorySync::providerName($provider);
$mySettings = is_array($SETTINGS ?? null) === true ? $SETTINGS : [];
$ready   = DirectorySync::detailsReady($provider, $mySettings);
// 🔐 Whose details these are decides who may run it (D-013).
$source  = DirectorySync::sourceFor($provider, $mySettings, InstallationSettings::layer());
$blocked = DirectorySync::whyNotAllowed($source, App::isRootAdmin(), $provider);
$googleGuide = Site::url('admin/integrations/google-directory');
$nightlyWhy  = DirectorySync::whyNightlyRefused($mode, $ready, $source, $state['lastHandRunAt']);

$csrf = Auth::csrfToken();
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? 'info');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
$saveUrl = Site::url('admin/integrations/directory-sync/save');
$runUrl  = Site::url('admin/integrations/directory-sync/run');

$pageTitle   = 'Directory sync';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Directory sync' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-address-book me-2" aria-hidden="true"></i>Directory sync</h1>
<p class="text-secondary">
    Compare the portal's accounts with your company's people list, in Microsoft (Microsoft Entra ID) or in Google Workspace. It finds two things:
    people in that list who have no portal account yet, so you can invite them, and portal accounts whose person has been
    switched off there, so a leaver does not keep their access.
</p>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $e($flashType); ?>" role="alert"><?php echo $e($flashMsg); ?></div>
<?php endif; ?>

<div class="alert alert-light border">
    <strong>Good to know.</strong>
    You can press <em>Run now</em> below at any time, and, once your host's scheduler is set up for it, it also runs by itself every night
    (see section 3). It never deletes anybody, never creates an account by itself (only when you tick a box and press a button, see below), and never touches an administrator. A company's own on-site Active Directory
    reaches the portal only after Microsoft's "Entra Connect" tool has copied it up to Microsoft Entra ID.
    <a href="<?php echo $e(Site::url('admin/integrations/sso-guide/microsoft')); ?>">Set up sign-in with Microsoft 365 first</a>
    (this uses the same Microsoft app), or <a href="<?php echo $e($googleGuide); ?>">set up the Google service account</a>.
</div>

<div class="card mb-4">
    <div class="card-header"><strong>0. Which people list?</strong></div>
    <div class="card-body">
        <form method="POST" action="<?php echo $e($saveUrl); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="set_provider">
            <div class="form-check mb-2">
                <input class="form-check-input" type="radio" name="provider" id="dsync-p-ms" value="ms365"<?php echo $isGoogle === false ? ' checked' : ''; ?>>
                <label class="form-check-label" for="dsync-p-ms"><strong>Microsoft Entra ID</strong> (Microsoft 365)</label>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="radio" name="provider" id="dsync-p-g" value="google"<?php echo $isGoogle === true ? ' checked' : ''; ?>>
                <label class="form-check-label" for="dsync-p-g"><strong>Google Workspace</strong></label>
            </div>
            <button type="submit" class="btn btn-outline-primary"<?php echo $blocked !== null ? ' disabled' : ''; ?>>Save</button>
        </form>
        <p class="small text-secondary mt-3 mb-0">
            One list at a time, on purpose: somebody who is in only one of the two lists would look as if they had left the other and be switched off.
            <strong>Changing the list starts the sync's memory again</strong>: who it has seen, and how many people it last read, are forgotten, and a sync
            that was On goes back to Preview. People the sync already switched off stay switched off.
        </p>
    </div>
</div>

<?php if ($isGoogle === true): ?>
<div class="card mb-4">
    <div class="card-header"><strong>1. Let the portal read your Google people list (once, by your Google administrator)</strong></div>
    <div class="card-body">
        <p class="small text-secondary mb-0">
            The portal reads it with a read-only Google "service account", the same one used for roles from Google groups. Making it takes a few minutes and
            has a step-by-step guide: <a href="<?php echo $e($googleGuide); ?>">Admin, Integrations, Google directory</a>. The portal asks Google only for each person's
            e-mail address and whether their account is suspended or archived, and keeps neither. Somebody who is suspended or archived in Google counts as
            "switched off" here.
        </p>
    </div>
</div>
<?php else: ?>
<div class="card mb-4">
    <div class="card-header"><strong>1. Let the portal read your people list (once, by your Microsoft administrator)</strong></div>
    <div class="card-body">
        <p class="small text-secondary">
            The portal asks Microsoft for one permission, called <strong>User.Read.All</strong>, of the "Application" kind (it works
            without anybody signed in). It lets the portal <em>read</em> your people list and nothing else: it cannot change, add or
            remove anybody in Microsoft. Microsoft's permission is a little wider than what the portal uses: it would allow reading
            names and phone numbers too. The portal asks only for each person's e-mail address and whether their account is switched on,
            and keeps neither. Somebody who can "grant admin consent" must do this, usually a Global Administrator or Privileged Role
            Administrator of your company's Microsoft account.
        </p>
        <ol>
            <li>Sign in to the <strong>Microsoft Entra admin centre</strong> as that administrator.</li>
            <li>In the left menu choose <strong>Entra ID</strong>, then <strong>App registrations</strong>, then the <strong>All applications</strong> tab.
                Open the app the portal uses for "Sign in with Microsoft" (the guide above shows its <em>Application (client) ID</em>).</li>
            <li>In the left menu of that app choose <strong>API permissions</strong>, then <strong>Add a permission</strong>.</li>
            <li>Choose <strong>Microsoft Graph</strong>, then <strong>Application permissions</strong> (not "Delegated permissions").</li>
            <li>Type <strong>User.Read.All</strong> in the search box, tick it, and press <strong>Add permissions</strong>.</li>
            <li>Back on the permissions list, press <strong>Grant admin consent for</strong> your company's name, then <strong>Yes</strong>.
                The permission's status should now show a green tick and "Granted for".</li>
            <li>Come back here, choose <strong>Preview</strong> below, save, and press <strong>Run now</strong>.</li>
        </ol>
        <p class="small text-secondary mb-0">
            If a run says "Microsoft refused to share the people list", step 6 was missed or has not finished: wait a minute and try again.
            If it says Microsoft "would not give the portal a key", the app's client secret has run out: make a new one under
            <em>Certificates &amp; secrets</em> and put it in Admin, Settings.
        </p>
    </div>
</div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong>2. Switch it on</strong>
        <span class="badge bg-<?php echo $mode === 'on' ? 'success' : ($mode === 'preview' ? 'info' : 'secondary'); ?>">
            <?php echo $mode === 'on' ? 'On' : ($mode === 'preview' ? 'Preview only' : 'Off'); ?>
        </span>
    </div>
    <div class="card-body">
        <?php if ($blocked !== null): ?>
            <div class="alert alert-warning" role="alert"><?php echo $e($blocked); ?></div>
        <?php elseif ($source === DirectorySync::CREDS_SHARED): ?>
            <div class="alert alert-info">These <?php echo $e($who); ?> details are shared by the whole installation. You can run this because you are a global administrator.
                A night-time run has nobody to ask, so the nightly run does <strong>not</strong> use shared details: give this organisation its own to let it run by itself.</div>
        <?php endif; ?>
        <?php if ($ready === false && $isGoogle === true): ?>
            <div class="alert alert-warning">The Google service account is not fully set up yet (its key file or the administrator's e-mail address is missing), so a run cannot work.
                <a href="<?php echo $e($googleGuide); ?>">Follow the Google guide</a>.</div>
        <?php elseif ($ready === false): ?>
            <div class="alert alert-warning">The Microsoft app for sign-in is not fully set up yet (its tenant ID, client ID or client secret is missing), so a run cannot work.
                <a href="<?php echo $e(Site::url('admin/integrations/sso-guide/microsoft')); ?>">Follow the Microsoft 365 guide</a>.</div>
        <?php endif; ?>
        <form method="POST" action="<?php echo $e($saveUrl); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="set_mode">
            <div class="form-check mb-2">
                <input class="form-check-input" type="radio" name="mode" id="dsync-off" value="off"<?php echo $mode === 'off' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="dsync-off"><strong>Off.</strong> Nothing is read from <?php echo $e($who); ?>.</label>
            </div>
            <div class="form-check mb-2">
                <input class="form-check-input" type="radio" name="mode" id="dsync-preview" value="preview"<?php echo $mode === 'preview' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="dsync-preview"><strong>Preview.</strong> Safe to try first. A run reads your people list and shows you
                    what it <em>would</em> do. Nobody's access is changed.</label>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="radio" name="mode" id="dsync-on" value="on"<?php echo $mode === 'on' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="dsync-on"><strong>On.</strong> A run also switches off the people <?php echo $e($who); ?> says are switched off
                    (their place in <em>this</em> organisation only), and signs them out of their other browsers.</label>
            </div>
            <button type="submit" class="btn btn-primary"<?php echo $blocked !== null ? ' disabled' : ''; ?>>Save</button>
        </form>
        <hr>
        <form method="POST" action="<?php echo $e($saveUrl); ?>" class="row g-2 align-items-end">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="set_cap">
            <div class="col-sm-4 col-md-3">
                <label class="form-label" for="dsync-cap">Most people one run may switch off</label>
                <input class="form-control" type="number" id="dsync-cap" name="cap" min="1" max="<?php echo (int) DirectorySync::MAX_CAP; ?>" value="<?php echo (int) $state['cap']; ?>" required>
            </div>
            <div class="col-auto"><button type="submit" class="btn btn-outline-primary"<?php echo $blocked !== null ? ' disabled' : ''; ?>>Save limit</button></div>
            <div class="col-12 form-text">
                A safety brake. If a run would switch off <em>more</em> people than this, it switches off <strong>nobody</strong> and shows you the list instead.
                From 1 to <?php echo (int) DirectorySync::MAX_CAP; ?>.
            </div>
        </form>
        <hr>
        <form method="POST" action="<?php echo $e($saveUrl); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="set_create">
            <input type="hidden" name="createShown" value="1">
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" id="dsync-create" name="createAccounts" value="1"<?php echo $state['createAccounts'] === true ? ' checked' : ''; ?>>
                <label class="form-check-label" for="dsync-create"><strong>Let me create accounts from a run's report.</strong>
                    Off by default. When ticked, the report of a hand run lists the people your directory has who have no account anywhere on the portal, with a
                    <em>Create accounts</em> button. Only a person pressing it makes anything (up to <?php echo (int) DirectorySync::MAX_CREATE; ?> at a time, never from the nightly run), and only while
                    new accounts by Microsoft or Google sign-in are allowed here. Each new account is an ordinary member of this organisation only, with no role and no password.</label>
            </div>
            <button type="submit" class="btn btn-outline-primary"<?php echo $blocked !== null ? ' disabled' : ''; ?>>Save</button>
        </form>
        <hr>
        <form method="POST" action="<?php echo $e($saveUrl); ?>" class="row g-2 align-items-end">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="set_grace">
            <div class="col-sm-4 col-md-3">
                <label class="form-label" for="dsync-grace">Hours to wait before switching somebody off</label>
                <input class="form-control" type="number" id="dsync-grace" name="graceHours" min="0" max="<?php echo (int) DirectorySync::MAX_GRACE_HOURS; ?>" value="<?php echo (int) $state['graceHours']; ?>" required>
            </div>
            <div class="col-auto"><button type="submit" class="btn btn-outline-primary"<?php echo $blocked !== null ? ' disabled' : ''; ?>>Save waiting time</button></div>
            <div class="col-12 form-text">
                A person the directory says has gone is not switched off the first time they are seen gone. A run in <strong>On</strong> mode starts a clock, and they are
                switched off only if still gone when a later run is at least this many hours on (so a short fault, or a person being moved between groups, costs nobody their access).
                0 means at once. From 0 to <?php echo (int) DirectorySync::MAX_GRACE_HOURS; ?>. In Preview the clock does not start; the report lists who would be waiting.
            </div>
        </form>
        <hr>
        <p class="small text-secondary">
            <strong>A big change stops and asks.</strong> If a run would switch off more than <?php echo (int) DirectorySync::LARGE_CHANGE_MIN_PEOPLE; ?> people <em>and</em> more than
            <?php echo (int) DirectorySync::LARGE_CHANGE_PERCENT; ?> in every 100 of the people this sync looks after, it switches off nobody and shows you the list. A person pressing
            <em>Run now</em> can then confirm that list. A nightly run never confirms by itself.
        </p>
        <p class="small text-secondary mb-0">
            <strong>What the portal never does:</strong> it never deletes or erases anybody, never creates an account by itself (only when you tick the box above and press the button on a report), and never switches off
            a global administrator or an administrator of this organisation (they are listed for a person to decide). It acts on nobody if <?php echo $e($who); ?>
            sends back an empty list, or fewer than half the people it sent last time. Somebody <?php echo $e($who); ?> no longer lists is only switched off if the portal
            has seen them there before, so members from outside the company are safe, and the first run only records who is there.
            If you switch somebody back on by hand, the portal leaves them alone until <?php echo $e($who); ?>'s answer for them changes.
            Switching someone off ends their place in this organisation only; switch them back on in Admin, Users.
        </p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>3. Run it</strong></div>
    <div class="card-body">
        <form method="POST" action="<?php echo $e($saveUrl); ?>" class="mb-3">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="set_nightly">
            <input type="hidden" name="nightlyShown" value="1">
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" name="nightly" id="dsync-nightly" value="1"<?php echo $state['nightly'] === true ? ' checked' : ''; ?>>
                <label class="form-check-label" for="dsync-nightly"><strong>Also run by itself every night</strong>, while this is on Preview or On.</label>
            </div>
            <button type="submit" class="btn btn-sm btn-outline-primary"<?php echo $blocked !== null ? ' disabled' : ''; ?>>Save</button>
            <div class="form-text">
                It runs only once your host's scheduler is set up to call the job: see <em>Admin, Scheduled jobs</em> (the job is called "the nightly directory sync").
                A night-time run follows every rule a run by hand does (the limit above, and refusing an empty or much smaller list), and three more:
                it does not use details shared by the whole installation, in mode On it acts only after somebody has pressed <em>Run now</em> once and seen what it does,
                and one organisation's problem never stops another's.
                <?php if ($nightlyWhy !== null && $nightlyWhy !== DirectorySync::OUTCOME_OFF && $state['nightly'] === true): ?>
                    <br><strong>Tonight it would not run:</strong> <?php echo $e(DirectorySync::outcomeWords($nightlyWhy, (int) $state['cap'], $provider)); ?>
                <?php endif; ?>
            </div>
        </form>
        <?php if ($state['lastRunAt'] !== null): ?>
            <p class="small mb-3">
                <strong>Last run:</strong> <?php echo $e((string) $state['lastRunAt']); ?> (UTC). <?php echo $e(DirectorySync::outcomeWords((string) $state['lastOutcome'], (int) $state['cap'], $provider)); ?>
                (<?php echo $state['lastRunBy'] === 'nightly' ? 'Run by itself in the night.' : 'Run by hand.'; ?>)
                Switched off: <strong><?php echo (int) $state['lastSwitchedOff']; ?></strong>.
                Would switch off: <strong><?php echo (int) $state['lastWouldSwitchOff']; ?></strong>.
                Left for a person to decide: <strong><?php echo (int) $state['lastHeldBack']; ?></strong>.
            </p>
        <?php else: ?>
            <p class="text-muted">Not run yet.</p>
        <?php endif; ?>
        <form method="POST" action="<?php echo $e($runUrl); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <button type="submit" class="btn btn-success"<?php echo ($mode === 'off' || $ready === false || $blocked !== null) ? ' disabled' : ''; ?>>
                <i class="fa-solid fa-play me-1" aria-hidden="true"></i>Run now
            </button>
            <span class="small text-secondary ms-2">
                <?php echo $mode === 'on' ? 'This will switch people off, up to your limit.' : ($mode === 'preview' ? 'Preview: nothing will be changed.' : 'Choose Preview or On above first.'); ?>
            </span>
        </form>
    </div>
</div>

<?php $dsWhich = 'both'; require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'directory-sources.php'; ?>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
