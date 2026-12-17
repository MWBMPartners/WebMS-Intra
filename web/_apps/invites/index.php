<?php
// Path: public_html/invites/index.php
/**
 * Invite Onboarding — admin list of issued invitations.
 *
 * @package   Portal\Invites
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/239
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    // The portal's own "Access denied" page, not a blank one with one word on it.
    Router::renderError(403);
    exit();
}

$db     = App::db();
$siteId = Site::id();

$invites = [];
$stmt = $db->prepare(
    'SELECT i.invitationID, i.email, i.intendedRole, i.expiresAt, '
    . '       i.acceptedAt, i.revokedAt, i.createdAt, '
    . '       u.fullName AS acceptedByName '
    . 'FROM tblInvitation i '
    . 'LEFT JOIN tblUsers u ON u.userID = i.acceptedByID '
    . 'WHERE i.siteID = ? '
    . 'ORDER BY i.createdAt DESC LIMIT 200'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $invites[] = $r;
    }
    $stmt->close();
}

$now = time();
$status = static function (array $r) use ($now): array {
    if ($r['acceptedAt'] !== null) {
        return ['Accepted', 'success'];
    }
    if ($r['revokedAt'] !== null) {
        return ['Revoked', 'secondary'];
    }
    if ((int) \Portal\Core\I18n::momentTimestamp((string) $r['expiresAt']) < $now) {
        return ['Expired', 'warning'];
    }
    return ['Pending', 'info'];
};

// 🔗 Links whose e-mail could not be sent (invites/save.php). Taken OUT of the
//    session here, before anything is drawn, so they are shown once and only
//    once; the page is not to be kept by anything.
$linksOnce = $_SESSION['invite_links_once'] ?? [];
unset($_SESSION['invite_links_once']);
if (is_array($linksOnce) === false) {
    $linksOnce = [];
}
if ($linksOnce !== []) {
    header('Cache-Control: private, no-store');
}

$pageTitle   = 'Invitations';
$pageSection = 'invites';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Invitations' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf = Auth::csrfToken();
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-envelope-open-text me-2"></i>Invitations</h1>
        <p class="text-secondary mb-0">Single-use invite links for new-member self-registration.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('invites/new'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus me-1"></i>New invitation</a>
</div>

<?php
// 💬 What the save page said. Read and removed here, so it is shown once.
$inviteMessage = is_string($_SESSION['flash_msg'] ?? null) === true ? $_SESSION['flash_msg'] : '';
$inviteType    = in_array($_SESSION['flash_type'] ?? '', ['success', 'danger', 'warning', 'info'], true) === true ? $_SESSION['flash_type'] : 'info';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
if ($inviteMessage !== ''): ?>
    <div class="alert alert-<?php echo $inviteType; ?>" role="alert"><?php echo htmlspecialchars($inviteMessage, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<?php if ($linksOnce !== []): ?>
    <div class="card border-warning mb-4" data-invite-links-once>
        <div class="card-body">
            <h2 class="h5">Give these links to the people you invited</h2>
            <p class="mb-3">They were not e-mailed, and they will not be shown again. Each link works once, for the person it names.</p>
            <?php foreach ($linksOnce as $n => $one): ?>
                <label class="form-label" for="invite-link-<?php echo (int) $n; ?>"><?php echo htmlspecialchars((string) ($one['email'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></label>
                <div class="input-group mb-3">
                    <input type="text" class="form-control" id="invite-link-<?php echo (int) $n; ?>" readonly data-portal-select-on-click
                           value="<?php echo htmlspecialchars((string) ($one['url'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="button" class="btn btn-outline-secondary" data-invite-copy="invite-link-<?php echo (int) $n; ?>">Copy</button>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <script nonce="<?php echo htmlspecialchars(App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
    document.querySelectorAll('[data-invite-copy]').forEach(function (button) {
        button.addEventListener('click', function () {
            var box = document.getElementById(button.getAttribute('data-invite-copy'));
            box.select();
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(box.value).then(function () { button.textContent = 'Copied'; });
            } else if (document.execCommand('copy')) {
                button.textContent = 'Copied';
            }
        });
    });
    </script>
<?php endif; ?>

<?php if (count($invites) === 0): ?>
    <div class="alert alert-info">No invitations sent yet.</div>
<?php else: ?>
    <div class="card">
        <div class="card-body">
            <div class="portal-data-list">
                <?php foreach ($invites as $r):
                    [$label, $cls] = $status($r);
                ?>
                    <div class="row py-2 border-bottom align-items-center">
                        <div class="col-md-4"><strong><?php echo htmlspecialchars((string) $r['email'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                        <div class="col-md-2"><span class="badge bg-light text-dark"><?php echo htmlspecialchars((string) ($r['intendedRole'] ?? 'user'), ENT_QUOTES, 'UTF-8'); ?></span></div>
                        <div class="col-md-2"><span class="badge bg-<?php echo $cls; ?>"><?php echo $label; ?></span></div>
                        <div class="col-md-2 small text-muted">
                            <?php if ($r['acceptedAt'] !== null): ?>
                                Accepted <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) $r['acceptedAt'], 'j M'), ENT_QUOTES, 'UTF-8'); ?>
                                <?php if ($r['acceptedByName'] !== null): ?>
                                    <br>→ <?php echo htmlspecialchars((string) $r['acceptedByName'], ENT_QUOTES, 'UTF-8'); ?>
                                <?php endif; ?>
                            <?php else: ?>
                                Expires <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) $r['expiresAt'], 'j M'), ENT_QUOTES, 'UTF-8'); ?>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-2 text-end">
                            <?php if ($label === 'Pending'): ?>
                                <form method="post" action="<?php echo htmlspecialchars(Site::url('invites/resend'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="invitationID" value="<?php echo (int) $r['invitationID']; ?>">
                                    <button type="submit" class="btn btn-outline-secondary btn-sm mb-1"
                                            data-confirm="Send this invitation again? A new link is made, and the link sent before will stop working.">Send again</button>
                                </form>
                                <form method="post" action="<?php echo htmlspecialchars(Site::url('invites/revoke'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="invitationID" value="<?php echo (int) $r['invitationID']; ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm"
                                            data-confirm="Revoke this invitation? The link will no longer work." data-confirm-destructive="true">Revoke</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
