<?php
// Path: _apps/admin/integrations/directory-sync/run.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Directory sync: Run now ▶️
 * -----------------------------------------------------------------------------
 * POST only, with the form token, for an administrator of the open organisation.
 * Runs `DirectorySync::run()` once and DRAWS THE REPORT IN THE SAME ANSWER
 * (no redirect), because the people it lists and the names it switched off are
 * deliberately kept nowhere: they exist only in this page. Reload it and they
 * are gone; run again to see them.
 *
 * Each person listed as "not invited yet" gets an Invite button that posts to
 * the ordinary invitation page's own handler. There is no "invite everybody"
 * button on purpose.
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
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

// 🔐 Shared installation-wide details are not this organisation's to read from (D-013).
$runDb       = App::db();
$provider    = DirectorySync::stateFor($runDb, Site::id())['provider'];
$source = DirectorySync::sourceFor($provider, is_array($SETTINGS ?? null) === true ? $SETTINGS : [], InstallationSettings::layer());
if (DirectorySync::whyNotAllowed($source, App::isRootAdmin(), $provider) !== null) {
    $_SESSION['flash_msg']  = (string) DirectorySync::whyNotAllowed($source, App::isRootAdmin(), $provider);
    $_SESSION['flash_type'] = 'warning';
    header('Location: ' . Site::url('admin/integrations/directory-sync'), true, 302);
    exit();
}

$db      = App::db();
$siteId  = Site::id();
$actorId = isset($_SESSION['user_id']) === true ? (int) $_SESSION['user_id'] : 0;
$state   = DirectorySync::stateFor($db, $siteId);
// ✅ "Run anyway" on a large change carries the number of people the person was SHOWN, so a confirmation
//    covers that list and no more (a different, bigger list stops again).
$confirmedUpTo = (isset($_POST['confirmUpTo']) === true && is_string($_POST['confirmUpTo']) === true && preg_match('/^\d{1,4}$/', $_POST['confirmUpTo']) === 1) ? (int) $_POST['confirmUpTo'] : 0;
$report  = DirectorySync::run($db, $siteId, $actorId, is_array($SETTINGS ?? null) === true ? $SETTINGS : [], DirectorySync::BY_HAND, $confirmedUpTo);

// The form token was just replaced by the check above; the buttons below need the new one.
$csrf = Auth::csrfToken();
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$back      = Site::url('admin/integrations/directory-sync');
$inviteUrl = Site::url('invites/save');
$whoName    = DirectorySync::providerName($provider);
$causeWords = static fn (string $c): string => $c === DirectorySync::CAUSE_DISABLED ? 'switched off in ' . $whoName : 'no longer in ' . $whoName . '\'s list';
$good = in_array($report['outcome'], [DirectorySync::OUTCOME_DONE, DirectorySync::OUTCOME_PREVIEW], true) === true;
$stopped = $report['outcome'] === DirectorySync::OUTCOME_OVER_CAP || $report['outcome'] === DirectorySync::OUTCOME_LARGE_CHANGE;
$flavour = $good === true ? 'success' : ($stopped === true ? 'warning' : 'danger');
$runUrl  = Site::url('admin/integrations/directory-sync/run');

$pageTitle   = 'Directory sync report';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Directory sync' => $back, 'Report' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-address-book me-2" aria-hidden="true"></i>Directory sync report</h1>

<div class="alert alert-<?php echo $e($flavour); ?>" role="status">
    <?php echo $e(DirectorySync::outcomeWords((string) $report['outcome'], (int) $state['cap'], $provider)); ?>
</div>

<p class="small text-secondary">
    This list is shown once and is not kept anywhere: leave this page and it is gone. Run again to see it again.
</p>

<?php if ($good === true || $stopped === true): ?>
    <div class="card mb-4">
        <div class="card-header"><strong>In short</strong></div>
        <div class="card-body">
            <ul class="mb-0">
                <li>People read from <?php echo $e($whoName); ?>: <strong><?php echo (int) $report['people']; ?></strong>. Matched to an account here: <strong><?php echo (int) $report['matched']; ?></strong>.</li>
                <li>Not invited yet: <strong><?php echo count($report['listed']) + (int) $report['listedMore']; ?></strong>.</li>
                <li>Switched off by this run: <strong><?php echo count($report['switchedOff']); ?></strong>.
                    Would be switched off: <strong><?php echo count($report['wouldSwitchOff']); ?></strong>.</li>
                <li>Waiting out the grace period: <strong><?php echo count($report['waiting']); ?></strong>.</li>
                <li>Left for a person to decide (administrators): <strong><?php echo count($report['protected']); ?></strong>.
                    Kept on because somebody switched them back on: <strong><?php echo (int) $report['keptOn']; ?></strong>.</li>
            </ul>
        </div>
    </div>

    <?php if (count($report['switchedOff']) > 0): ?>
        <div class="card mb-4 border-danger">
            <div class="card-header"><strong>Switched off by this run</strong></div>
            <div class="card-body">
                <p class="small text-secondary">Their place in this organisation is switched off and they were signed out of their other browsers. Nothing was deleted. To undo one, switch the person back on in Admin, Users: the portal then leaves them alone.</p>
                <?php foreach ($report['switchedOff'] as $p): ?>
                    <div class="py-1 border-bottom"><strong><?php echo $e($p['name']); ?></strong> <span class="text-muted">— <?php echo $e($causeWords($p['cause'])); ?></span></div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if (count($report['wouldSwitchOff']) > 0): ?>
        <div class="card mb-4 border-warning">
            <div class="card-header"><strong>Would be switched off (nothing was changed)</strong></div>
            <div class="card-body">
                <?php foreach ($report['wouldSwitchOff'] as $p): ?>
                    <div class="py-1 border-bottom"><strong><?php echo $e($p['name']); ?></strong> <span class="text-muted">— <?php echo $e($causeWords($p['cause'])); ?></span></div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($report['outcome'] === DirectorySync::OUTCOME_LARGE_CHANGE && count($report['wouldSwitchOff']) > 0): ?>
        <div class="card mb-4 border-warning">
            <div class="card-body">
                <p class="mb-2">If this list is right, you can confirm it. The portal will run again, read the directory afresh, and switch off whoever is due then, but only if that is
                    <strong>no more than <?php echo count($report['wouldSwitchOff']); ?> people</strong> (the number shown here; if things have changed they may not be exactly the same people, and more than that stops again).</p>
                <form method="POST" action="<?php echo $e($runUrl); ?>" class="m-0">
                    <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                    <input type="hidden" name="confirmUpTo" value="<?php echo count($report['wouldSwitchOff']); ?>">
                    <button type="submit" class="btn btn-warning">Run anyway</button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if (count($report['waiting']) > 0): ?>
        <div class="card mb-4 border-secondary">
            <div class="card-header"><strong>Waiting out the grace period (nothing was changed)</strong></div>
            <div class="card-body">
                <p class="small text-secondary">The directory says these people have gone, but they are switched off only if it still says so when the waiting time is over. Somebody who is back in the directory has their clock stopped.</p>
                <?php foreach ($report['waiting'] as $p): ?>
                    <div class="py-1 border-bottom"><strong><?php echo $e($p['name']); ?></strong> <span class="text-muted">— <?php echo $e($causeWords($p['cause'])); ?>;
                        <?php echo (int) $p['hoursLeft']; ?> hour<?php echo (int) $p['hoursLeft'] === 1 ? '' : 's'; ?> to wait<?php echo $report['mode'] === DirectorySync::MODE_PREVIEW ? ' once a run in On mode has seen them' : ''; ?></span></div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if (count($report['protected']) > 0): ?>
        <div class="card mb-4 border-info">
            <div class="card-header"><strong>Administrators the directory says are switched off: for you to decide</strong></div>
            <div class="card-body">
                <p class="small text-secondary">The portal never switches an administrator off by itself. If one has really left, switch them off in Admin, Users.</p>
                <?php foreach ($report['protected'] as $p): ?>
                    <div class="py-1 border-bottom"><strong><?php echo $e($p['name']); ?></strong> <span class="text-muted">— <?php echo $e($causeWords($p['cause'])); ?></span></div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($state['createAccounts'] === true && count($report['listed']) > 0 && (int) $report['listedMore'] === 0 && count($report['listed']) <= DirectorySync::MAX_CREATE && $report['mode'] !== DirectorySync::MODE_OFF): ?>
        <div class="card mb-4 border-primary">
            <div class="card-body">
                <p class="mb-2">You have allowed making accounts from this report. Pressing the button makes an account for each address below that <strong>no account anywhere on the portal holds</strong>,
                    as an ordinary member of this organisation with no role and no password (they sign in with <?php echo $e($whoName); ?>). It runs again first and makes accounts only for addresses on the list below, and only one account for each person (their main address, not an alias). Somebody who asked for their details to be erased may still be in your directory: look at the list.</p>
                <form method="POST" action="<?php echo $e(Site::url('admin/integrations/directory-sync/create')); ?>" class="m-0">
                    <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                    <?php foreach ($report['listed'] as $address): ?>
                        <input type="hidden" name="shown[]" value="<?php echo $e($address); ?>">
                    <?php endforeach; ?>
                    <button type="submit" class="btn btn-primary">Create accounts</button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <div class="card mb-4">
        <div class="card-header"><strong>In <?php echo $e($whoName); ?>, with no account here yet</strong></div>
        <div class="card-body">
            <?php if (count($report['listed']) === 0): ?>
                <p class="text-muted mb-0">Everybody switched on in <?php echo $e($whoName); ?> already has an account here.</p>
            <?php else: ?>
                <p class="small text-secondary">Press <em>Invite</em> to send that person the usual invitation (as an ordinary user, valid for 7 days). Nothing is created until they accept it.</p>
                <?php foreach ($report['listed'] as $address): ?>
                    <div class="d-flex justify-content-between align-items-center py-1 border-bottom">
                        <span class="font-monospace"><?php echo $e($address); ?></span>
                        <form method="POST" action="<?php echo $e($inviteUrl); ?>" class="m-0">
                            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                            <input type="hidden" name="emails" value="<?php echo $e($address); ?>">
                            <input type="hidden" name="role" value="user">
                            <button type="submit" class="btn btn-sm btn-outline-primary">Invite</button>
                        </form>
                    </div>
                <?php endforeach; ?>
                <?php if ((int) $report['listedMore'] > 0): ?>
                    <p class="small text-muted mt-2 mb-0">…and <?php echo (int) $report['listedMore']; ?> more, not shown.</p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<p><a class="btn btn-outline-secondary" href="<?php echo $e($back); ?>">Back to Directory sync</a></p>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
