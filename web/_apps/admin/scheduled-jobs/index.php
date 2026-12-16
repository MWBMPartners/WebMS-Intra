<?php
// Path: _apps/admin/scheduled-jobs/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin → Scheduled jobs ⏰
 * -----------------------------------------------------------------------------
 * One row per job in ScheduledJobs::JOBS: what stops if it does not run, how
 * often to call it, when it counts as stopped, when it last ran, and whether
 * its token is set. From here a global administrator makes the tokens; the
 * handler (save.php) shows each new token once, with the lines to paste into
 * the hosting panel.
 *
 * THIS PAGE NEVER PRINTS A TOKEN. It asks only whether one is set.
 *
 * GLOBAL ADMINISTRATORS ONLY. One token serves every organisation on the
 * installation, so this is not an organisation administrator's to see or
 * change. Anybody else gets the same "page not found" as an address that does
 * not exist.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\PortalAddress;
use Portal\Core\PortalCheck;
use Portal\Core\Router;
use Portal\Core\ScheduledJobs;
use Portal\Core\ScheduledJobTokens;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isRootAdmin() !== true) {
    Router::renderError(404);
    return;
}

$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

$tokenStates = ScheduledJobTokens::states($mysqli);
$jobStates   = ScheduledJobs::state($mysqli);
$notNeeded   = PortalCheck::jobsNotNeeded($mysqli);
$missing     = count(array_keys($tokenStates, ScheduledJobTokens::MISSING, true));

// One sentence about the last run. Each case is a whole sentence of its own.
$lastRun = static function (array $facts): string {
    $ago = $facts['seconds'] === null ? '' : ScheduledJobs::howLongAgo((int) $facts['seconds']);
    switch ($facts['status']) {
        case ScheduledJobs::RECENT:
            if ($facts['outcome'] === ScheduledJobs::OUTCOME_FAILED) {
                return 'Ran ' . $ago . ', but could not finish its work. Look in Admin, Errors.';
            }
            if ($facts['outcome'] === ScheduledJobs::OUTCOME_REFUSED) {
                return 'Called ' . $ago . ' and did nothing: it is switched off, already running, or had nothing due.';
            }
            return 'Ran ' . $ago . '.';
        case ScheduledJobs::OVERDUE:
            return 'Last finished ' . $ago . ', which is longer than it should be. Check that your scheduler is still calling it.';
        case ScheduledJobs::DIED_PART_WAY:
            return 'Started ' . $ago . ' and never finished. Look in Admin, Errors.';
        case ScheduledJobs::RUNNING_NOW:
            return 'Started ' . $ago . ' and has not finished yet.';
        case ScheduledJobs::COULD_NOT_READ:
            return 'The record of its runs could not be read.';
        default:
            return 'No run recorded yet.';
    }
};

$pageTitle   = 'Scheduled jobs';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Scheduled jobs' => ''];

$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? 'info');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

$csrf    = Auth::csrfToken();
$saveUrl = Site::url('admin/scheduled-jobs/save');

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="h3 mb-2"><i class="fa-solid fa-clock me-2" aria-hidden="true"></i>Scheduled jobs</h1>
<p class="text-secondary">
    Some of the portal&rsquo;s work has to be started from outside, on a timer. Your hosting panel does this
    (it is usually called &ldquo;Cron jobs&rdquo; or &ldquo;Scheduled tasks&rdquo;). Each job has a
    <strong>token</strong>: a long random password that only your scheduler knows, and a job refuses to run
    until its token is made. Make the tokens here and the portal gives you the lines to paste into the panel.
</p>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $h($flashType); ?>" role="alert"><?php echo $h($flashMsg); ?></div>
<?php endif; ?>

<?php if (PortalAddress::saved() === ''): ?>
    <div class="alert alert-warning" role="alert">
        The portal&rsquo;s own web address is not set, so the scheduler lines cannot be filled in for you.
        <a class="alert-link" href="<?php echo $h(Site::url('admin/settings/organisation')); ?>">Set the address first</a>,
        then come back here.
    </div>
<?php endif; ?>

<?php if ($missing > 0): ?>
    <div class="card border-primary mb-4">
        <div class="card-body">
            <p class="mb-2">
                <?php echo $missing === 1 ? 'One token has' : $missing . ' tokens have'; ?> not been made yet.
                You can make them all in one go. You will be shown the tokens and the scheduler lines once, so
                have your hosting panel open. Tokens that are already set are left alone.
            </p>
            <form method="post" action="<?php echo $h($saveUrl); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                <input type="hidden" name="action" value="missing">
                <button type="submit" class="btn btn-primary">Make all missing tokens</button>
            </form>
        </div>
    </div>
<?php endif; ?>

<ul class="portal-data-list">
    <?php foreach (ScheduledJobs::JOBS as $jobKey => $facts): ?>
        <?php
        $key    = $facts['token'];
        $state  = $tokenStates[$key];
        $sharing = [];
        foreach (ScheduledJobs::JOBS as $otherKey => $other) {
            if ($otherKey !== $jobKey && $other['token'] === $key) {
                $sharing[] = $other['name'];
            }
        }
        ?>
        <li class="portal-data-row" data-job="<?php echo $h($jobKey); ?>">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <h2 class="h6 mb-1"><?php echo $h(ucfirst($facts['name'])); ?></h2>
                <?php if ($state === ScheduledJobTokens::SET): ?>
                    <span class="badge text-bg-success">Token set</span>
                <?php elseif ($state === ScheduledJobTokens::UNREADABLE): ?>
                    <span class="badge text-bg-danger">Token cannot be read</span>
                <?php else: ?>
                    <span class="badge text-bg-warning">No token yet</span>
                <?php endif; ?>
            </div>
            <dl class="row small mb-2">
                <dt class="col-sm-4 col-lg-3">If it does not run, this stops</dt>
                <dd class="col-sm-8 col-lg-9"><?php echo $h($facts['whatStops']); ?></dd>
                <dt class="col-sm-4 col-lg-3">Call it</dt>
                <dd class="col-sm-8 col-lg-9">
                    <?php echo $h(ScheduledJobs::CALLING[$jobKey]['every']); ?>.
                    It counts as stopped after <?php echo $h(ScheduledJobs::lengthInWords($facts['overdue'])); ?> without a run.
                </dd>
                <dt class="col-sm-4 col-lg-3">Last run</dt>
                <dd class="col-sm-8 col-lg-9"><?php echo $h($lastRun($jobStates[$jobKey])); ?></dd>
                <dt class="col-sm-4 col-lg-3">Address</dt>
                <dd class="col-sm-8 col-lg-9 text-break"><code>/<?php echo $h($jobKey); ?>?<?php echo $h(ScheduledJobs::CALLING[$jobKey]['param']); ?>=&hellip;</code></dd>
            </dl>
            <?php if (in_array($jobKey, $notNeeded, true) === true): ?>
                <p class="small text-secondary mb-2">You can leave this one out for now: its app is switched off and none of its work is waiting.</p>
            <?php endif; ?>
            <?php if (count($sharing) > 0): ?>
                <p class="small text-secondary mb-2">This token is shared with: <?php echo $h(implode(', ', $sharing)); ?>.</p>
            <?php endif; ?>
            <form method="post" action="<?php echo $h($saveUrl); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                <input type="hidden" name="action" value="one">
                <input type="hidden" name="token" value="<?php echo $h($key); ?>">
                <?php if ($state === ScheduledJobTokens::MISSING): ?>
                    <button type="submit" class="btn btn-sm btn-outline-primary">Make a token</button>
                <?php else: ?>
                    <details>
                        <summary class="small">Replace this token</summary>
                        <p class="small mt-2 mb-2">
                            The old token stops working at once<?php echo count($sharing) > 0 ? ', for every job that shares it' : ''; ?>,
                            so the job will not run again until you have pasted the new line into your scheduler.
                        </p>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="confirmReplace" value="1" required id="confirm-<?php echo $h(str_replace('/', '-', $jobKey)); ?>">
                            <label class="form-check-label small" for="confirm-<?php echo $h(str_replace('/', '-', $jobKey)); ?>">I will update my scheduler</label>
                        </div>
                        <button type="submit" class="btn btn-sm btn-outline-danger">Replace token</button>
                    </details>
                <?php endif; ?>
            </form>
        </li>
    <?php endforeach; ?>
</ul>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
