<?php
// Path: _apps/admin/integrations/chat-alerts/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Chat alerts 💬
 * -----------------------------------------------------------------------------
 * Where an organisation's administrator pastes a Microsoft Teams (Workflows),
 * Slack or Google Chat incoming-webhook address, chooses which kinds of event
 * post in that channel, and presses "Send a test message".
 *
 * The address is a SECRET: it is never drawn back onto this page, not even in
 * part. The page says only whether one is set and for which company. All the
 * rules live in `Portal\Core\ChatAlerts`; the writes are in `save.php`.
 *
 * Routes (seeded by migration 337 and full_schema.sql):
 *   admin/integrations/chat-alerts       → this file
 *   admin/integrations/chat-alerts/save  → save.php (POST: save, test, remove)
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
use Portal\Core\ChatAlerts;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}

$siteId = Site::id();
$cfg    = ChatAlerts::settingsFor($mysqli, $siteId);

// 📨 The last few notes for this organisation: the words, the state and ONE reason word, never an address.
$recent = [];
$stmt   = $mysqli->prepare(
    'SELECT `kind`, `title`, `status`, `attemptCount`, `reason`, `createdAt` FROM `tblChatAlerts` '
    . 'WHERE `siteID` = ? ORDER BY `createdAt` DESC, `alertID` DESC LIMIT 10'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $res = $stmt->get_result();
    while (($r = $res->fetch_assoc()) !== null) {
        $recent[] = $r;
    }
    $stmt->close();
}

$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

$pageTitle   = 'Chat alerts';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Chat alerts' => ''];
$csrf        = htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8');
$saveUrl     = htmlspecialchars(Site::url('admin/integrations/chat-alerts/save'), ENT_QUOTES, 'UTF-8');
$e           = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

if ($flashMsg !== '') {
    echo '<div class="alert alert-' . $e($flashType !== '' ? (string) $flashType : 'info') . '">' . $e((string) $flashMsg) . '</div>';
}

$reasonWords = [
    'refused'     => 'the address was refused',
    'not-allowed' => 'the address is written in a way that is not allowed',
    'too-slow'    => 'the chat company took too long',
    'unreachable' => 'the chat company could not be reached',
    'http-status' => 'the chat company answered with an error',
    'no-curl'     => 'this server cannot send outside',
    'not-set-up'  => 'no address was saved any more',
];
?>
<div class="container py-3" style="max-width:960px;">
    <h1 class="h4 mb-2"><i class="fa-solid fa-comments me-2 text-primary"></i>Chat alerts</h1>
    <p class="text-muted small">
        Post a short note in your organisation's own Microsoft Teams, Slack or Google Chat channel when something happens
        here. Paste the channel's <strong>incoming webhook</strong> address, choose what may post, and send a test.
        <a href="<?php echo $e(Site::url('help/chat-alerts')); ?>">How do I get that address?</a>
    </p>

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h6">Channel</h2>
            <?php if ($cfg['isSet'] === false): ?>
                <p class="mb-2"><span class="badge text-bg-secondary">Not set up</span> Nothing is posted until an address is saved.</p>
            <?php elseif ($cfg['readable'] === false): ?>
                <p class="mb-2"><span class="badge text-bg-danger">Cannot be read</span>
                    An address is saved, but this installation's encryption key no longer opens it. Paste the address again.</p>
            <?php else: ?>
                <p class="mb-2"><span class="badge text-bg-success">Set up</span>
                    An address for <strong><?php echo $e(ChatAlerts::PROVIDERS[(string) $cfg['provider']]['name']); ?></strong> is saved.
                    For safety it is never shown again, not even in part. Paste a new one to replace it.</p>
            <?php endif; ?>

            <form method="post" action="<?php echo $saveUrl; ?>" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <input type="hidden" name="action" value="save">
                <div class="mb-3">
                    <label for="chatAddress" class="form-label">
                        <?php echo $cfg['isSet'] === true ? 'Replace the address (leave empty to keep it)' : 'Incoming webhook address'; ?>
                    </label>
                    <input type="password" class="form-control" id="chatAddress" name="address" maxlength="2000"
                           autocomplete="off" spellcheck="false" placeholder="https://…">
                    <div class="form-text">
                        It must begin <code>https://</code> and come from Microsoft Teams (a Workflows webhook), Slack or Google Chat.
                        Anyone holding this address can post in the channel, so it is stored encrypted and is never written to a log.
                    </div>
                </div>

                <h3 class="h6">What may post</h3>
                <?php foreach (ChatAlerts::KINDS as $kind => $info): ?>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="events[]" id="ev_<?php echo $e($kind); ?>"
                               value="<?php echo $e($kind); ?>"<?php echo in_array($kind, $cfg['events'], true) === true ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="ev_<?php echo $e($kind); ?>">
                            <strong><?php echo $e($info['name']); ?></strong>
                            <span class="d-block small text-muted"><?php echo $e($info['says']); ?></span>
                        </label>
                    </div>
                <?php endforeach; ?>
                <p class="small text-muted mt-3">
                    <i class="fa-solid fa-lock me-1"></i>Prayer requests, thanks and praise, pastoral care, children's check-in, giving,
                    visitors and anything else about a person are <strong>never</strong> posted, whatever is ticked.
                </p>
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>Save</button>
            </form>

            <?php if ($cfg['isSet'] === true): ?>
                <hr>
                <div class="d-flex flex-wrap gap-2">
                    <form method="post" action="<?php echo $saveUrl; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="action" value="test">
                        <button type="submit" class="btn btn-outline-primary"><i class="fa-solid fa-paper-plane me-1"></i>Send a test message</button>
                    </form>
                    <form method="post" action="<?php echo $saveUrl; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="action" value="remove">
                        <button type="submit" class="btn btn-outline-danger"
                                data-confirm="Remove the channel address and stop posting? You will have to paste it again to turn chat alerts back on.">
                            <i class="fa-solid fa-trash me-1"></i>Remove the address
                        </button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <h2 class="h6">Recent notes</h2>
    <?php if ($recent === []): ?>
        <p class="text-muted small">Nothing has been posted yet.</p>
    <?php else: ?>
        <div class="portal-data-list">
            <?php foreach ($recent as $r): ?>
                <div class="portal-data-row">
                    <div class="fw-semibold"><?php echo $e((string) $r['title']); ?></div>
                    <div class="small text-muted">
                        <?php echo $e(ChatAlerts::KINDS[(string) $r['kind']]['name'] ?? (string) $r['kind']); ?>
                        &middot; <?php echo $e((string) $r['status']); ?>
                        <?php if ($r['reason'] !== null && $r['reason'] !== ''): ?>
                            &middot; <?php echo $e($reasonWords[(string) $r['reason']] ?? 'it did not arrive'); ?>
                        <?php endif; ?>
                        &middot; <?php echo $e((string) $r['createdAt']); ?> UTC
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
