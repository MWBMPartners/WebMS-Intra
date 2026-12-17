<?php
// Path: _apps/admin/integrations/teams/index.php
/**
 * Admin — Microsoft Teams meetings: whether they are ready, the step-by-step
 * set-up in Microsoft Entra, and who in this organisation has connected.
 *
 * NOTHING IS SAVED HERE, on purpose. Teams has no keys of its own: it reuses
 * the Microsoft app this installation registered for "Sign in with
 * Microsoft", so the only setting is the app's on/off switch, which lives on
 * Admin, Apps like every other app's. A second Save button for the same
 * Microsoft keys would be a second place to get them wrong.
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
use Portal\Core\I18n;
use Portal\Core\PortalAddress;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\Teams;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$siteId   = Site::id();
$settings = App::settings();
$callback = PortalAddress::absolute(Teams::CALLBACK_ROUTE);
$blocker  = Teams::whyNotReady($settings, $callback);
$appReady = Teams::appCredentials($settings) !== null;

$people = [];
$stmt = $mysqli->prepare(
    'SELECT `t`.`teamsAccountEmail`, `t`.`createdAt`, `u`.`fullName`, '
    . '(SELECT COUNT(*) FROM `tblTeamsMeeting` `m` WHERE `m`.`accountID` = `t`.`accountID`) AS `meetings` '
    . 'FROM `tblTeamsAccount` `t` INNER JOIN `tblUsers` `u` ON `u`.`userID` = `t`.`userID` '
    . 'WHERE `t`.`siteID` = ? ORDER BY `u`.`fullName`'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $people[] = $r;
    }
    $stmt->close();
}

$pageTitle   = 'Microsoft Teams';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Microsoft Teams' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-brands fa-microsoft me-2"></i>Microsoft Teams</h1>
<p class="text-secondary">
    Lets the people who look after an event add a Microsoft Teams meeting to it, from the event's own page.
    Each person connects their own work or school Microsoft account once (on My Account, Microsoft Teams), and the
    meeting is created in <strong>their</strong> account. Members who can see the event then see a "Join on Teams" link.
</p>

<?php if ($blocker === ''): ?>
    <div class="alert alert-success"><i class="fa-solid fa-check-circle me-1"></i>Ready. People can connect their Microsoft account and add Teams meetings to events.</div>
<?php else: ?>
    <div class="alert alert-warning"><?php echo htmlspecialchars($blocker, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header"><strong>Setting it up, step by step</strong></div>
    <div class="card-body">
        <p>Teams uses the same Microsoft app as "Sign in with Microsoft". You need to be able to change that app in
           Microsoft Entra (Microsoft's admin centre for accounts), or ask whoever can.</p>
        <ol>
            <li class="mb-2">
                <strong>Finish "Sign in with Microsoft" first.</strong>
                <?php if ($appReady === true): ?>
                    <span class="badge bg-success">done</span>
                <?php else: ?>
                    <span class="badge bg-secondary">not yet</span>
                    The app's tenant, client ID and client secret are set with the other sign-in settings.
                <?php endif; ?>
            </li>
            <li class="mb-2">
                <strong>Add this return address</strong> to the app: in Microsoft Entra open
                <em>App registrations</em>, choose the portal's app, then <em>Authentication</em>, and under <em>Web</em>
                add this redirect address exactly as shown:
                <?php if ($callback !== ''): ?>
                    <div class="mt-1"><code class="user-select-all"><?php echo htmlspecialchars($callback, ENT_QUOTES, 'UTF-8'); ?></code></div>
                <?php else: ?>
                    <div class="mt-1 text-danger">The portal does not know its own web address yet. Set it on Admin, Settings, Organisation, then come back.</div>
                <?php endif; ?>
                <div class="small text-muted mt-1">If this installation serves several organisations at different addresses, add the address shown on this page for each one.</div>
            </li>
            <li class="mb-2">
                <strong>Add the permission.</strong> In the same app open <em>API permissions</em>, choose
                <em>Add a permission</em>, <em>Microsoft Graph</em>, <em>Delegated permissions</em>, and tick
                <code>OnlineMeetings.ReadWrite</code>. (<code>User.Read</code> and <code>offline_access</code> are usually there already; add them if not.)
            </li>
            <li class="mb-2">
                <strong>Optional: approve it for everybody.</strong> Press <em>Grant admin consent</em> so that people are not each
                asked to agree, and so that organisations which only let administrators approve apps can use it.
            </li>
            <li class="mb-2">
                <strong>Switch the app on</strong> for this organisation on
                <a href="<?php echo htmlspecialchars(Site::url('admin/apps'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Apps</a>
                <?php if ((string) ($settings['teams']['enabled'] ?? '0') === '1'): ?><span class="badge bg-success">on</span><?php endif; ?>.
            </li>
            <li>
                <strong>Tell the people who run events</strong> to open My Account, Microsoft Teams, and press Connect.
                Only an administrator, or someone listed as a coordinator of an event, can add a meeting to it.
            </li>
        </ol>
        <p class="small text-muted mb-0">
            Only work or school Microsoft accounts whose organisation allows Teams meetings can create one. If Microsoft refuses,
            the portal says so on the event page; it cannot see your Microsoft 365 policies to say why.
        </p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Who has connected in this organisation</strong></div>
    <div class="card-body">
        <?php if (count($people) === 0): ?>
            <p class="text-muted mb-0">Nobody has connected a Microsoft account yet.</p>
        <?php else: ?>
            <div class="portal-data-list">
                <?php foreach ($people as $p): ?>
                    <div class="row py-2 border-bottom">
                        <div class="col-md-4"><strong><?php echo htmlspecialchars((string) $p['fullName'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                        <div class="col-md-4 small text-muted"><?php echo htmlspecialchars((string) ($p['teamsAccountEmail'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-md-2 small text-muted"><?php echo (int) $p['meetings']; ?> meeting(s)</div>
                        <div class="col-md-2 small text-muted text-md-end"><?php echo htmlspecialchars(I18n::formatMoment((string) $p['createdAt']), ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="small text-muted mt-2 mb-0">Each person disconnects their own account from My Account, Microsoft Teams.</p>
        <?php endif; ?>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
