<?php
// Path: _apps/admin/integrations/directory-sync/create.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Directory sync: Create accounts ➕
 * -----------------------------------------------------------------------------
 * POST only, with the form token, for an administrator of the open organisation,
 * and only where the organisation ticked "Let me create accounts from a run's
 * report". Asks `DirectorySync::createAccounts()` (the ONE place the rules are),
 * and draws the result in the same answer: the addresses made are shown once and
 * kept nowhere. Never called by a scheduled job.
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

$db       = App::db();
$siteId   = Site::id();
$actorId  = isset($_SESSION['user_id']) === true ? (int) $_SESSION['user_id'] : 0;
$provider = DirectorySync::stateFor($db, $siteId)['provider'];
$merged   = is_array($SETTINGS ?? null) === true ? $SETTINGS : [];
$back     = Site::url('admin/integrations/directory-sync');

// 🔐 Shared installation-wide details are not this organisation's to read from (D-013).
$source = DirectorySync::sourceFor($provider, $merged, InstallationSettings::layer());
$why    = DirectorySync::whyNotAllowed($source, App::isRootAdmin(), $provider);
if ($why !== null) {
    $_SESSION['flash_msg']  = $why;
    $_SESSION['flash_type'] = 'warning';
    header('Location: ' . $back, true, 302);
    exit();
}

// The addresses the person was SHOWN: only those may be made (anybody else who has appeared stops the press).
$shown = [];
if (isset($_POST['shown']) === true && is_array($_POST['shown']) === true) {
    foreach (array_slice($_POST['shown'], 0, 200) as $one) {
        if (is_string($one) === true && DirectorySync::normaliseEmail($one) !== '') {
            $shown[] = DirectorySync::normaliseEmail($one);
        }
    }
}
$result = DirectorySync::createAccounts($db, $siteId, $actorId, $merged, $shown);

$words = match ($result['outcome']) {
    'done'        => count($result['created']) . ' account(s) made. ' . ($result['skipped'] > 0 ? $result['skipped'] . ' address(es) were left alone because an account already holds them, they are not a person\'s main address, or they could not be made.' : ''),
    'not_enabled' => 'Making accounts from a report is not switched on for this organisation, or the sync is off. Nothing was made.',
    'not_allowed' => 'New accounts by Microsoft or Google sign-in are switched off here, and the portal follows that rule. Nothing was made.',
    'too_many'    => 'That is more than ' . DirectorySync::MAX_CREATE . ' people at once. Nothing was made: invite them in smaller groups.',
    'stale'       => 'The directory now lists somebody without an account who was not on the list you were shown, so nothing was made. Run again and look at the new list.',
    DirectorySync::OUTCOME_SHRUNK => 'The directory sent back far fewer people than last time, which looks like a failed read, so nothing was made.',
    default       => DirectorySync::outcomeWords((string) $result['outcome'], 0, $provider)
        . (count($result['created']) > 0 ? ' ' . count($result['created']) . ' account(s) were made before it stopped; they are listed below.' : ' Nothing was made.'),
};
$good = $result['outcome'] === 'done';

$csrf = Auth::csrfToken();
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$pageTitle   = 'Directory sync: accounts';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Directory sync' => $back, 'Accounts' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-user-plus me-2" aria-hidden="true"></i>Directory sync: accounts</h1>
<div class="alert alert-<?php echo $good === true ? 'success' : 'warning'; ?>" role="status"><?php echo $e($words); ?></div>

<?php if (count($result['created']) > 0): ?>
    <div class="card mb-4">
        <div class="card-header"><strong>Accounts made (shown once, kept nowhere)</strong></div>
        <div class="card-body">
            <p class="small text-secondary">Each is an ordinary member of this organisation with no role. They sign in with <?php echo $e(DirectorySync::providerName($provider)); ?>. Their name was made from their address; they can change it. To give a role, use Admin, Users.</p>
            <?php foreach ($result['created'] as $address): ?>
                <div class="py-1 border-bottom font-monospace"><?php echo $e($address); ?></div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<p><a class="btn btn-outline-secondary" href="<?php echo $e($back); ?>">Back to Directory sync</a></p>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
