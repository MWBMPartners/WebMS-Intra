<?php
// Path: _apps/admin/scheduled-jobs/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin → Scheduled jobs: make or replace a job token 🔑
 * -----------------------------------------------------------------------------
 * POST only. Two actions: `one` (the token named by `token`) and `missing`
 * (every token that has no value yet).
 *
 * THIS IS THE ONE HANDLER IN THE PORTAL THAT ANSWERS A SUCCESSFUL POST WITH A
 * PAGE INSTEAD OF A REDIRECT, AND THAT IS DELIBERATE. A redirect would have to
 * carry the new token to the next request, in the session or in the address,
 * and a token must be in neither: sessions are files on disk, and addresses
 * reach server logs and browser histories. So the token is printed here, in
 * the answer to this one press, and exists nowhere else except encrypted in
 * the database. Reloading re-sends a form token that has already been spent,
 * so a reload is refused and shows nothing.
 *
 * Refusals carry no secret, so they redirect back with a message as usual.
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
use Portal\Core\Logger;
use Portal\Core\PortalAddress;
use Portal\Core\Router;
use Portal\Core\ScheduledJobTokens;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isRootAdmin() !== true) {
    Router::renderError(404);
    return;
}

$back = static function (string $message, string $type): never {
    if ($message !== '') {
        $_SESSION['flash_msg']  = $message;
        $_SESSION['flash_type'] = $type;
    }
    header('Location: ' . Site::url('admin/scheduled-jobs'));
    exit();
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $back('', 'info');
}
if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    $back('That page had been open too long, or was sent twice, so nothing was changed. Please press the button again.', 'danger');
}

$action = is_string($_POST['action'] ?? null) === true ? $_POST['action'] : '';
if ($action === 'missing') {
    // Never replaces anything, whatever else was posted with it.
    $keys    = null;
    $replace = false;
} elseif ($action === 'one') {
    $key = is_string($_POST['token'] ?? null) === true ? $_POST['token'] : '';
    if (in_array($key, ScheduledJobTokens::keys(), true) === false) {
        $back('That is not one of the scheduled jobs\' tokens. Nothing was changed.', 'danger');
    }
    $keys    = [$key];
    $replace = ($_POST['confirmReplace'] ?? '') === '1';
} else {
    $back('Nothing was changed.', 'danger');
}

$result = ScheduledJobTokens::make($mysqli, $keys, $replace);
if ($result['ok'] === false) {
    if ($result['why'] === 'needs-confirm') {
        $back('That token is already set. To replace it, tick "I will update my scheduler" first. Nothing was changed.', 'warning');
    }
    if ($result['why'] === 'cannot-encrypt') {
        $back('No token was made, because the portal cannot encrypt it: its key file (enc.key, in the _auth_keys folder) is missing or cannot be read.', 'danger');
    }
    $back('No token was made: the database did not accept the change. Please try again, and look in Admin, Errors if it happens again.', 'danger');
}
if ($result['made'] === []) {
    $back('Every token is already set, so there was nothing to make.', 'info');
}

// 📝 The record names the SETTINGS and never a value.
$new = array_values(array_diff(array_keys($result['made']), $result['replaced']));
if ($new !== []) {
    Logger::activity('ScheduledJobTokenMade', 'Made a scheduled job token for: ' . implode(', ', $new), $_SESSION['user_id'] ?? null);
}
if ($result['replaced'] !== []) {
    Logger::activity('ScheduledJobTokenReplaced', 'Replaced the scheduled job token for: ' . implode(', ', $result['replaced']), $_SESSION['user_id'] ?? null);
}

// 🚫 No browser or proxy may keep a copy of this answer.
header('Cache-Control: no-store, private');

$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

$address = PortalAddress::saved();
$lines   = ScheduledJobTokens::schedulerLines($result['made'], $address !== '' ? $address : 'https://YOUR-PORTAL-ADDRESS');

$pageTitle   = count($result['made']) === 1 ? 'Your new token' : 'Your new tokens';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Scheduled jobs' => Site::url('admin/scheduled-jobs'), $pageTitle => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="h3 mb-3"><i class="fa-solid fa-key me-2" aria-hidden="true"></i><?php echo $h($pageTitle); ?></h1>

<div class="alert alert-warning" role="alert">
    <strong>Copy these now.</strong> This is the only time the portal will show them. Once you leave or reload
    this page they cannot be shown again (you can always replace a token with a new one).
</div>

<?php if ($address === ''): ?>
    <div class="alert alert-danger" role="alert">
        The portal&rsquo;s own web address is not set, so the lines below say
        <code>https://YOUR-PORTAL-ADDRESS</code>. Replace that with your portal&rsquo;s address before you use them.
        You can <a class="alert-link" href="<?php echo $h(Site::url('admin/settings/organisation')); ?>" target="_blank" rel="noopener">set the address here</a>
        (it opens in a new tab, so this page stays as it is).
    </div>
<?php endif; ?>

<h2 class="h5">Lines for your scheduler</h2>
<p class="small">
    One line per job. In your hosting panel, add each as its own scheduled job. If the panel asks for the timing
    and the command separately, the timing is the first five parts and the command is everything from
    <code>curl</code> onwards. Click in the box to select everything.
</p>
<textarea class="form-control font-monospace small mb-4" rows="<?php echo count($lines) + 1; ?>" wrap="off" readonly
          aria-label="Scheduler lines" data-portal-select-on-click data-scheduler-lines><?php echo $h(implode("\n", $lines)); ?></textarea>

<h2 class="h5">The token<?php echo count($result['made']) === 1 ? '' : 's'; ?> on their own</h2>
<p class="small">You only need these if you are building the lines yourself. Keep them as private as a password.</p>
<ul class="portal-data-list mb-4">
    <?php foreach ($result['made'] as $settingName => $plain): ?>
        <li class="portal-data-row">
            <label class="form-label small mb-1" for="token-<?php echo $h(str_replace('.', '-', $settingName)); ?>"><code><?php echo $h($settingName); ?></code></label>
            <input type="text" class="form-control font-monospace" readonly data-portal-select-on-click
                   id="token-<?php echo $h(str_replace('.', '-', $settingName)); ?>"
                   data-token-for="<?php echo $h($settingName); ?>" value="<?php echo $h($plain); ?>">
        </li>
    <?php endforeach; ?>
</ul>

<a class="btn btn-primary" href="<?php echo $h(Site::url('admin/scheduled-jobs')); ?>">I have copied them</a>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
