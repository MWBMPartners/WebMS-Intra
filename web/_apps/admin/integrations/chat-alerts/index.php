<?php
// Path: _apps/admin/integrations/chat-alerts/index.php
/**
 * Admin — Chat alerts: the step-by-step guide for each chat tool, the list of
 * channels with the notices each one gets, and a "Send a test message" button.
 *
 * The saved address is a SECRET and is never printed back: each row shows only
 * which chat service's host it points at. Everything saved goes through the
 * handler beside this page (`chat-alerts/save`).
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
use Portal\Core\ChatAlerts;
use Portal\Core\I18n;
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
$post   = Site::url('admin/integrations/chat-alerts/save');

$channels = [];
$stmt = $mysqli->prepare(
    'SELECT `channelID`, `channelLabel`, `service`, `webhookSealed`, `eventKeys`, `isActive`, `lastResult`, `lastAttemptAt` '
    . 'FROM `tblChatAlertChannel` WHERE `siteID` = ? ORDER BY `channelLabel`, `channelID` LIMIT 50'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $channels = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? 'info');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
if (in_array($flashType, ['success', 'danger', 'warning', 'info'], true) === false) {
    $flashType = 'info';
}

$appOn = \Portal\Core\AppRegistry::isEnabledForSite('chat-alerts', $siteId);

/** The tick-boxes for a set of chosen notice keys. */
$eventBoxes = static function (array $chosen, string $idPrefix) use ($esc): string {
    $out = '<input type="hidden" name="eventKeys_shown" value="1">';
    foreach (ChatAlerts::EVENTS as $key => $meta) {
        $id   = $esc($idPrefix . '-' . str_replace('.', '-', $key));
        $out .= '<div class="form-check mb-1"><input class="form-check-input" type="checkbox" name="eventKeys[]" value="' . $esc($key) . '" id="' . $id . '"'
            . (in_array($key, $chosen, true) === true ? ' checked' : '') . '>'
            . '<label class="form-check-label" for="' . $id . '">' . $esc($meta['label'])
            . '<span class="d-block small text-muted">' . $esc($meta['help']) . '</span></label></div>';
    }

    return $out;
};

$pageTitle   = 'Chat alerts';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Chat alerts' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-comment-dots me-2"></i>Chat alerts</h1>
<p class="text-secondary">
    Post short notices into a channel of your team chat (Microsoft Teams, Slack or Google Chat) when something happens in the portal.
    Each notice is a few fixed words, sometimes a number, and a link back to the portal. <strong>Names, titles, amounts and anything a person typed are never sent</strong>,
    and a prayer request is announced only as "a new prayer request was shared". An anonymous request is announced only if you tick its own separate notice for a channel.
</p>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $esc($flashType); ?>" role="status"><?php echo $esc($flashMsg); ?></div>
<?php endif; ?>
<?php if ($appOn === false): ?>
    <div class="alert alert-warning">Chat alerts are switched off for this organisation, so nothing is being sent. Switch the app on at
        <a href="<?php echo $esc(Site::url('admin/apps')); ?>">Admin, Apps</a>.</div>
<?php endif; ?>
<?php if (SecretSettings::seal('check') === null): ?>
    <div class="alert alert-danger">This installation has no working key file, so addresses cannot be saved safely. Ask whoever looks after the server to check it.</div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header"><strong>Step 1. Make an address in your chat tool</strong></div>
    <div class="card-body">
        <p class="mb-2">Each channel you want notices in needs its own "incoming webhook address". It is a long secret web address: anyone who has it can post into that one channel, so treat it like a password. You paste it into Step 2 below and the portal keeps it scrambled and never shows it again.</p>
        <details class="mb-2">
            <summary class="fw-semibold">Microsoft Teams</summary>
            <ol class="mt-2">
                <li>Open the Teams channel you want the notices in.</li>
                <li>Next to the channel name, choose the three dots (<em>More options</em>), then <em>Workflows</em>.</li>
                <li>Search for <em>Post to a channel when a webhook request is received</em> and choose it.</li>
                <li>Give the workflow a name (for example "Portal notices") and choose <em>Next</em>.</li>
                <li>Check the team and channel are the right ones, then choose <em>Add workflow</em>.</li>
                <li>Teams shows an address. Choose <em>Copy link</em> and keep it for Step 2.</li>
            </ol>
            <p class="small text-muted">If you do not see Workflows, your Microsoft 365 administrator may have switched it off. Older "Incoming Webhook" connector addresses also work, until Microsoft retires them.</p>
        </details>
        <details class="mb-2">
            <summary class="fw-semibold">Slack</summary>
            <ol class="mt-2">
                <li>Go to api.slack.com/apps and choose <em>Create New App</em>, then <em>From scratch</em>.</li>
                <li>Name it (for example "Portal notices"), pick your workspace and choose <em>Create App</em>.</li>
                <li>In the left-hand list choose <em>Incoming Webhooks</em> and turn the switch <em>On</em>.</li>
                <li>At the bottom choose <em>Add New Webhook to Workspace</em>, pick the channel and choose <em>Allow</em>.</li>
                <li>Copy the <em>Webhook URL</em> shown in the table and keep it for Step 2.</li>
            </ol>
        </details>
        <details class="mb-2">
            <summary class="fw-semibold">Google Chat</summary>
            <ol class="mt-2">
                <li>Open the Google Chat space you want the notices in (on the web, at chat.google.com).</li>
                <li>Click the space's name at the top, then <em>Apps &amp; integrations</em>.</li>
                <li>Choose <em>Webhooks</em>, then <em>Add webhook</em>.</li>
                <li>Give it a name (for example "Portal notices") and choose <em>Save</em>.</li>
                <li>Choose the copy button beside the address and keep it for Step 2.</li>
            </ol>
            <p class="small text-muted">Webhooks in Google Chat are only available on Google Workspace accounts, and your Workspace administrator may need to allow them.</p>
        </details>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Step 2. Add the channel to the portal</strong></div>
    <div class="card-body">
        <form method="post" action="<?php echo $esc($post); ?>" class="row g-3">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="action" value="add">
            <div class="col-md-5">
                <label class="form-label" for="ca-label">A name for this channel</label>
                <input class="form-control" id="ca-label" name="channelLabel" maxlength="100" required placeholder="For example: Office team">
                <div class="form-text">Only you see this name. It is never sent to the chat.</div>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="ca-service">Chat tool</label>
                <select class="form-select" id="ca-service" name="service" required>
                    <?php foreach (ChatAlerts::SERVICES as $key => $name): ?>
                        <option value="<?php echo $esc($key); ?>"><?php echo $esc($name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12">
                <label class="form-label" for="ca-address">The address you copied</label>
                <input class="form-control" id="ca-address" name="address" type="password" autocomplete="off" required spellcheck="false">
                <div class="form-text"><strong>WhatsApp:</strong> there is no web address. Paste <code>phone number ID|group ID|access token</code> from your WhatsApp business account, joined by vertical bars. The group must be one your business number created through WhatsApp's Groups service (eight people at most); it cannot post into an existing community, channel or broadcast list. Use it for urgent messages to a small team.</div>
                <div class="form-text">Only addresses that really belong to the chat tool you chose are accepted. It is hidden as you paste it, and it is kept scrambled.</div>
            </div>
            <div class="col-12">
                <div class="fw-semibold mb-1">What should this channel be told about?</div>
                <div class="form-text mb-2">Everything is off until you tick it. You can change this later.</div>
                <?php echo $eventBoxes([], 'ca-new'); ?>
            </div>
            <div class="col-12"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-plus me-1"></i>Add channel</button></div>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Your channels</strong></div>
    <div class="card-body">
        <?php if (count($channels) === 0): ?>
            <p class="text-muted mb-0">No channels yet. Follow the two steps above to add one.</p>
        <?php endif; ?>
        <?php foreach ($channels as $c):
            $cid     = (int) $c['channelID'];
            $address = SecretSettings::open((string) $c['webhookSealed']);
            $host    = $address === null ? '' : ChatAlerts::hostToShow($address);
            $chosen  = ChatAlerts::splitEvents((string) $c['eventKeys']);
            $result  = (string) ($c['lastResult'] ?? '');
            ?>
            <div class="border rounded p-3 mb-3">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                    <div>
                        <strong><?php echo $esc((string) $c['channelLabel']); ?></strong>
                        <span class="badge bg-secondary ms-1"><?php echo $esc(ChatAlerts::SERVICES[(string) $c['service']] ?? (string) $c['service']); ?></span>
                        <?php if ((int) $c['isActive'] === 1): ?><span class="badge bg-success">on</span><?php else: ?><span class="badge bg-warning text-dark">switched off</span><?php endif; ?>
                        <div class="small text-muted">
                            <?php if ($host !== ''): ?>Address saved (points at <?php echo $esc($host); ?>).<?php else: ?><span class="text-danger">The saved address could not be read. Paste it again below.</span><?php endif; ?>
                            <?php if ($result !== ''): ?>
                                Last send: <?php echo $esc(ChatAlerts::RESULT_WORDS[$result] ?? 'unknown'); ?>
                                <?php if ((string) ($c['lastAttemptAt'] ?? '') !== ''): ?>(<?php echo $esc(I18n::formatMoment((string) $c['lastAttemptAt'])); ?>)<?php endif; ?>
                            <?php else: ?>Nothing sent yet.<?php endif; ?>
                        </div>
                    </div>
                    <div class="d-flex gap-2">
                        <form method="post" action="<?php echo $esc($post); ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                            <input type="hidden" name="action" value="test">
                            <input type="hidden" name="channelID" value="<?php echo $cid; ?>">
                            <button class="btn btn-sm btn-outline-primary" type="submit"><i class="fa-solid fa-paper-plane me-1"></i>Send a test message</button>
                        </form>
                        <form method="post" action="<?php echo $esc($post); ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="channelID" value="<?php echo $cid; ?>">
                            <button class="btn btn-sm btn-outline-secondary" type="submit"><?php echo (int) $c['isActive'] === 1 ? 'Switch off' : 'Switch on'; ?></button>
                        </form>
                    </div>
                </div>
                <details class="mt-2">
                    <summary class="small">Change name, notices or address</summary>
                    <form method="post" action="<?php echo $esc($post); ?>" class="row g-3 mt-1">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="channelID" value="<?php echo $cid; ?>">
                        <div class="col-md-6">
                            <label class="form-label" for="ca-l-<?php echo $cid; ?>">Name</label>
                            <input class="form-control" id="ca-l-<?php echo $cid; ?>" name="channelLabel" maxlength="100" required value="<?php echo $esc((string) $c['channelLabel']); ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="ca-a-<?php echo $cid; ?>">New address (leave empty to keep the saved one)</label>
                            <input class="form-control" id="ca-a-<?php echo $cid; ?>" name="address" type="password" autocomplete="off" spellcheck="false">
                        </div>
                        <div class="col-12"><?php echo $eventBoxes($chosen, 'ca-' . $cid); ?></div>
                        <div class="col-12"><button class="btn btn-primary btn-sm" type="submit">Save changes</button></div>
                    </form>
                    <form method="post" action="<?php echo $esc($post); ?>" class="mt-2">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="channelID" value="<?php echo $cid; ?>">
                        <button class="btn btn-outline-danger btn-sm" type="submit">Delete this channel</button>
                        <span class="small text-muted ms-2">Deleting it here does not remove the address in your chat tool. Remove it there too if you no longer want it to work.</span>
                    </form>
                </details>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<p class="small text-muted">
    Notices are sent as the page finishes, so a slow chat tool never makes anybody wait, and a notice that cannot be delivered is simply missed (it is not tried again).
    The portal keeps one word about the last attempt on each channel, never what the chat tool said.
</p>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
