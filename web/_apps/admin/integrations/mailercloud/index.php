<?php
// Path: _apps/admin/integrations/mailercloud/index.php
/**
 * Admin — Mailercloud: keep a Mailercloud newsletter list in step with the
 * members who ticked the newsletter choice. The saved key is a SECRET and is
 * never printed back. Everything saved goes through `mailercloud/save`.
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
use Portal\Core\Mailercloud;
use Portal\Core\SecretSettings;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}

$siteId = Site::id();
$esc    = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$csrf   = $esc(Auth::csrfToken());
$post   = Site::url('admin/integrations/mailercloud/save');

$setup = ['isActive' => 0, 'hasKey' => false, 'listId' => '', 'lastResult' => '', 'lastRunAt' => ''];
$stmt  = $mysqli->prepare('SELECT isActive, apiKeySealed, listId, lastResult, lastRunAt FROM tblMailercloudSetup WHERE siteID = ? LIMIT 1');
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row !== null) {
        $setup = [
            'isActive'   => (int) $row['isActive'],
            'hasKey'     => ($row['apiKeySealed'] ?? '') !== '',
            'listId'     => (string) $row['listId'],
            'lastResult' => (string) $row['lastResult'],
            'lastRunAt'  => (string) ($row['lastRunAt'] ?? ''),
        ];
    }
}
$heldCount = 0;
$cnt = $mysqli->prepare('SELECT COUNT(*) AS n FROM tblMailercloudMember WHERE siteID = ?');
if ($cnt !== false) {
    $cnt->bind_param('i', $siteId);
    $cnt->execute();
    $heldCount = (int) ($cnt->get_result()->fetch_assoc()['n'] ?? 0);
    $cnt->close();
}
$resultWords = Mailercloud::RESULT_WORDS[$setup['lastResult']] ?? Mailercloud::RESULT_WORDS['failed'];

$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? 'info');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
if (in_array($flashType, ['success', 'danger', 'warning', 'info'], true) === false) {
    $flashType = 'info';
}

$pageTitle   = 'Mailercloud';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Mailercloud' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-envelope-open-text me-2"></i>Mailercloud</h1>
<p class="text-secondary">
    Mailercloud is an online service for sending newsletters. When this is switched on, the portal puts the e-mail address of each member
    who <strong>ticked the newsletter choice</strong> on one Mailercloud list, and takes it off again when they untick it, leave this organisation,
    or have their details erased. <strong>Only the e-mail address is sent</strong>: no name, no telephone number. A member who has never made the
    choice is not sent.
</p>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $esc($flashType); ?>" role="status"><?php echo $esc($flashMsg); ?></div>
<?php endif; ?>
<?php if (SecretSettings::seal('check') === null): ?>
    <div class="alert alert-danger">This installation has no working key file, so the Mailercloud key cannot be saved safely. Ask whoever looks after the server to check it.</div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header"><strong>Settings</strong></div>
    <div class="card-body">
        <form method="post" action="<?php echo $esc($post); ?>" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="action" value="save">
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" name="isActive" value="1" id="mc-active"<?php echo $setup['isActive'] === 1 ? ' checked' : ''; ?>>
                <label class="form-check-label" for="mc-active">Keep the Mailercloud list in step with members who ticked the newsletter choice</label>
                <div class="form-text">Switching this off takes everybody the portal sent back off the list, at the next run of the mail job.</div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="mc-key">Mailercloud key</label>
                <input class="form-control" type="password" name="apiKey" id="mc-key" autocomplete="new-password" spellcheck="false"
                       placeholder="<?php echo $setup['hasKey'] === true ? 'A key is saved. Leave empty to keep it.' : 'Paste the key here'; ?>">
                <div class="form-text">In Mailercloud, open Settings, then API, and create a key. The portal keeps it scrambled and never shows it again.</div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="mc-list">List identifier</label>
                <input class="form-control" type="text" name="listId" id="mc-list" maxlength="60" value="<?php echo $esc($setup['listId']); ?>" spellcheck="false">
                <div class="form-text">The identifier of the Mailercloud list that opted-in members go on. It is shown beside the list in Mailercloud.</div>
            </div>
            <button type="submit" class="btn btn-primary">Save</button>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Check the connection</strong></div>
    <div class="card-body">
        <p class="mb-2">Asks Mailercloud for the first page of the account's lists, to check the saved key is accepted. Nothing is added or changed.</p>
        <form method="post" action="<?php echo $esc($post); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="action" value="check">
            <button type="submit" class="btn btn-outline-secondary"<?php echo $setup['hasKey'] === true ? '' : ' disabled'; ?>>Check the key</button>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Where it stands</strong></div>
    <div class="card-body">
        <p class="mb-1">Members the portal has put on the list: <strong><?php echo (int) $heldCount; ?></strong>.</p>
        <p class="mb-1">Last run: <?php echo $esc($resultWords); ?><?php echo $setup['lastRunAt'] !== '' ? ' (' . $esc($setup['lastRunAt']) . ' UTC)' : ''; ?></p>
        <p class="small text-muted mb-0">The mail job (the same scheduled address that sends waiting e-mail) does the work, a few dozen contacts at a time.
            A person who unsubscribes through Mailercloud's own link is <strong>not</strong> read back: they stay ticked in the portal until they untick it there.</p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Sending the portal's own e-mail through Mailercloud</strong></div>
    <div class="card-body">
        <p class="mb-2">Mailercloud also offers a relay for ordinary, one-off messages (reminders, sign-in links). The portal's existing "mail server" route can use it:
            on <a href="<?php echo $esc(Site::url('admin/integrations/email')); ?>">Admin, Integrations, E-mail</a>, choose the mail server (SMTP) route and enter the details
            Mailercloud shows under its Transactional settings, Settings, SMTP Configuration.</p>
        <ul class="mb-0">
            <li>Server: <code>smtp-prod.mailrcld.com</code>, port <code>587</code>, with STARTTLS.</li>
            <li>Sign in with the user name and password Mailercloud shows there. Making a new password stops the old one working at once.</li>
            <li>The address you send from must belong to a domain verified in Mailercloud.</li>
        </ul>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
