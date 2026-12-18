<?php
// Path: _apps/account/integrations/teams/index.php
/**
 * My account — connect or disconnect my own Microsoft account for Teams
 * meetings. Every Teams meeting a person creates for an event is made in
 * THEIR account (the owner's choice), so each person connects once here.
 *
 * Reached only while the Teams app is switched on: the router gates this
 * address through AppRegistry::ROUTES_OUTSIDE_PREFIX.
 *
 * @package   Portal\Account
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\I18n;
use Portal\Core\PortalAddress;
use Portal\Core\Site;
use Portal\Core\Teams;

Auth::ensureSession();
Auth::requireLogin();

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

// 🧭 Whatever stands in the way, in words a person can act on ('' = nothing).
$blocker = Teams::whyNotReady(App::settings(), PortalAddress::absolute(Teams::CALLBACK_ROUTE));

$account = null;
$meetingCount = 0;
$stmt = $mysqli->prepare(
    'SELECT `accountID`, `teamsAccountEmail`, `createdAt`, `updatedAt` FROM `tblTeamsAccount` WHERE `siteID` = ? AND `userID` = ? LIMIT 1'
);
if ($stmt !== false) {
    $stmt->bind_param('ii', $siteId, $userId);
    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}
if ($account !== null) {
    $accountId = (int) $account['accountID'];
    $c = $mysqli->prepare('SELECT COUNT(*) AS `n` FROM `tblTeamsMeeting` WHERE `accountID` = ?');
    if ($c !== false) {
        $c->bind_param('i', $accountId);
        $c->execute();
        $meetingCount = (int) ($c->get_result()->fetch_assoc()['n'] ?? 0);
        $c->close();
    }
}

$flashMsg  = (string) ($_SESSION['flash_msg']  ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? '');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
$csrf = Auth::csrfToken();

$pageTitle   = 'Microsoft Teams — My Account';
$pageSection = 'account';
$breadcrumbs = ['Dashboard' => Site::url(''), 'My Account' => Site::url('account'), 'Microsoft Teams' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType !== '' ? $flashType : 'info', ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-brands fa-microsoft me-2"></i>Microsoft Teams</h1>
<p class="text-secondary">
    Connect your work or school Microsoft account so you can add a Teams meeting to an event you look after.
    Each meeting is created in <strong>your</strong> Microsoft account, and appears in your Teams calendar.
</p>

<?php if ($account !== null): ?>
    <div class="card mb-4">
        <div class="card-body">
            <p class="mb-2"><i class="fa-solid fa-check-circle text-success me-1"></i>Connected: <strong><?php echo htmlspecialchars((string) ($account['teamsAccountEmail'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong></p>
            <p class="small text-muted mb-3">
                Connected <?php echo htmlspecialchars(I18n::formatMoment((string) $account['createdAt']), ENT_QUOTES, 'UTF-8'); ?>.
                <?php echo (int) $meetingCount; ?> event meeting(s) made through this connection.
            </p>
            <form method="post" action="<?php echo htmlspecialchars(Site::url('account/integrations/teams/disconnect'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit" class="btn btn-outline-danger btn-sm"
                        data-confirm="Disconnect your Microsoft account? The Teams links on events you created through it will be removed from the portal. The meetings themselves stay in your Teams calendar until you delete them there.">Disconnect</button>
            </form>
            <p class="small text-muted mt-3 mb-0">
                Disconnecting removes the portal's keys for your account and the Teams links on the events you created through it.
                It does not delete the meetings from Teams. To stop the portal's access completely, you can also remove it from your
                Microsoft account's own list of apps you have allowed.
            </p>
        </div>
    </div>
<?php elseif ($blocker !== ''): ?>
    <div class="alert alert-info"><?php echo htmlspecialchars($blocker, ENT_QUOTES, 'UTF-8'); ?></div>
<?php else: ?>
    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h5">How connecting works</h2>
            <ol class="mb-3">
                <li>Press <strong>Connect Microsoft Teams</strong>. You are taken to Microsoft's own page.</li>
                <li>Choose your <strong>work or school</strong> account (a personal Microsoft account cannot create Teams meetings this way).</li>
                <li>Microsoft asks whether this portal may create online meetings for you and read your name and e-mail address. Choose <strong>Accept</strong>.</li>
                <li>You come back here, connected. You only do this once.</li>
            </ol>
            <p class="small text-muted">
                If Microsoft says an administrator must approve the app, ask whoever looks after your organisation's Microsoft 365.
                The portal never sees your Microsoft password.
            </p>
            <a href="<?php echo htmlspecialchars(Site::url('account/integrations/teams/connect'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary"><i class="fa-solid fa-link me-1"></i>Connect Microsoft Teams</a>
        </div>
    </div>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
