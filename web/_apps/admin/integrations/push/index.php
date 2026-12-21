<?php
// Path: _apps/admin/integrations/push/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Web Push configuration 🔔🔑 (#322)
 * -----------------------------------------------------------------------------
 * Owner-facing setup page for VAPID (RFC 8292) + RFC 8291 Web Push. Exactly
 * the same "INERT until configured" pattern as PayPal/Cloudflare Stream:
 * `WebPush::isConfigured()` gates every send path AND the client bootstrap
 * (no public key ⇒ no subscribe button anywhere), so this page's banner is
 * the single source of truth for "is this doing anything yet".
 *
 * The VAPID private key is NEVER re-displayed once saved — this page shows
 * only a "configured ✔" badge and a SHA-256 fingerprint (first 8 hex) of
 * the PUBLIC key, exactly the precedent `admin/integrations/cloudflare-
 * stream/index.php` set for its signing key PEM.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026 MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.1.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/322
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/943
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\InstallationSettings;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\WebPush;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$db     = App::db();
$siteId = Site::id();

// 🏢 THE INSTALLATION'S OWN ROWS, never the merged settings (#943, #674). save.php
//    writes every field on this page installation-wide (`siteID IS NULL`), the key
//    pair included, so every box and every key line shows THAT row. WHAT WAS WRONG:
//    they were read from the merged settings, where the open organisation's own row
//    has already won, so a global administrator who opened this page inside such an
//    organisation saw ITS values, pressed Save untouched, and made them every
//    organisation's. The banner below ($isConfigured) still says whether push works
//    for THIS organisation, which is the merged answer and a different question.
$settings = InstallationSettings::value('push') ?? [];
$settings = is_array($settings) === true ? $settings : [];
$installWideDiffering = InstallationSettings::differsHere('push');

$enabled        = (string) ($settings['enabled'] ?? 'false') === 'true';
$publicKey      = (string) ($settings['vapidPublicKey'] ?? '');
$hasPrivateKey  = ((string) ($settings['vapidPrivateKey'] ?? '')) !== '';
$contact        = (string) ($settings['contact'] ?? '');
$ttlGolive      = (string) ($settings['ttl']['golive'] ?? '900');
$ttlReminder    = (string) ($settings['ttl']['reminder'] ?? '3600');
$autoGolive     = (string) ($settings['golive']['auto'] ?? 'false') === 'true';
$broadcast      = (string) ($settings['reminders']['broadcast'] ?? 'false') === 'true';
$allowlist      = (string) ($settings['endpointHostAllowlist'] ?? '');

$isConfigured = WebPush::isConfigured();
$fingerprint  = $publicKey !== '' ? strtoupper(substr(hash('sha256', $publicKey), 0, 8)) : '';

// 📊 Subscription counts for this site — never endpoint lists, counts only
//    (§7 security checklist item 4: no enumeration surface on this page).
//
// ⚠️ WHAT WAS WRONG HERE (#612): these numbers counted every stored device that was switched on. Since 13 October 2026
// only a device WITH AN ACCOUNT is ever sent anything (WebPush::sendToChannel() leaves out a device with no account,
// and one whose account, or whose membership of this organisation, is switched off), so the numbers over-counted the
// people a notice would reach. The per-channel numbers and the total below now count only a device that will be sent
// notices, with the SAME rule as the sender's query ($reachable: keep the two together), and one more number says how
// many switched-on devices will never be sent anything. WHAT THIS CANNOT DO: say who has switched a kind of notice off
// for themselves ("We're live now" and so on); that is each person's own choice and is applied when a notice is sent.
$counts = ['livestream' => 0, 'reminders' => 0, 'announcements' => 0, 'active' => 0, 'unsent' => 0, 'pruned' => 0];
$reachable = 'ps.isActive = 1 AND ps.userID IS NOT NULL '
    . 'AND EXISTS (SELECT 1 FROM tblUsers u WHERE u.userID = ps.userID AND u.isActive = 1) '
    . 'AND NOT EXISTS (SELECT 1 FROM tblUserSites us WHERE us.userID = ps.userID AND us.siteID = ps.siteID AND us.isActive = 0)';
$stmt = $db->prepare(
    "SELECT SUM(" . $reachable . " AND ps.channels LIKE '%\"livestream\"%') AS liveN, "
    . "SUM(" . $reachable . " AND ps.channels LIKE '%\"reminders\"%') AS remN, "
    . "SUM(" . $reachable . " AND ps.channels LIKE '%\"announcements\"%') AS annN, "
    . 'SUM(' . $reachable . ') AS activeN, SUM(ps.isActive = 1) AS switchedOnN, SUM(ps.isActive = 0) AS prunedN '
    . 'FROM tblPushSubscriptions ps WHERE ps.siteID = ?'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row !== null) {
        $counts['livestream']    = (int) ($row['liveN'] ?? 0);
        $counts['reminders']     = (int) ($row['remN'] ?? 0);
        $counts['announcements'] = (int) ($row['annN'] ?? 0);
        $counts['active']        = (int) ($row['activeN'] ?? 0);
        $counts['unsent']        = (int) ($row['switchedOnN'] ?? 0) - $counts['active'];
        $counts['pruned']        = (int) ($row['prunedN'] ?? 0);
    }
}

$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

$csrf = htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8');

$pageTitle   = 'Web push integration';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Web Push' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType !== '' ? $flashType : 'info', ENT_QUOTES, 'UTF-8'); ?>">
        <?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?>
    </div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-solid fa-bell me-2"></i>Web push integration</h1>
<p class="text-secondary">
    Sends "we're live now" and service-reminder browser notifications (#322) — VAPID (RFC 8292)
    signed, end-to-end encrypted per RFC 8291. No third-party service account is required; the
    push services (Chrome/FCM, Firefox, Safari, Edge) route messages using your own key pair.
</p>

<?php if ($isConfigured === true): ?>
    <div class="alert alert-success d-flex align-items-center gap-2">
        <i class="fa-solid fa-circle-check"></i>
        <div><strong>Configured and active.</strong> Subscribers can enable push at <code>/account/notifications</code>.</div>
    </div>
<?php else: ?>
    <div class="alert alert-warning d-flex align-items-center gap-2">
        <i class="fa-solid fa-triangle-exclamation"></i>
        <div>
            <strong>Inert.</strong> Web Push does nothing on this install yet — generate or paste a VAPID key
            pair, set a contact, and tick "Enable Web Push" below.
        </div>
    </div>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'install-wide-notice.php'; ?>

<div class="card mb-4">
    <div class="card-header"><strong>VAPID key pair</strong></div>
    <div class="card-body">
        <p class="mb-2">
            Public key:
            <?php if ($publicKey !== ''): ?>
                <span class="badge bg-success">configured</span>
                <code class="ms-1">fingerprint <?php echo htmlspecialchars($fingerprint, ENT_QUOTES, 'UTF-8'); ?>…</code>
            <?php else: ?>
                <span class="badge bg-secondary">not set</span>
            <?php endif; ?>
        </p>
        <p class="mb-3">
            Private key:
            <?php if ($hasPrivateKey === true): ?>
                <span class="badge bg-success">configured (encrypted at rest)</span>
            <?php else: ?>
                <span class="badge bg-secondary">not set</span>
            <?php endif; ?>
        </p>

        <div class="row g-3">
            <div class="col-md-6">
                <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/integrations/push/save'), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                    <input type="hidden" name="action" value="generate">
                    <button type="submit" class="btn btn-primary"
                            data-confirm="Generate a NEW VAPID key pair? Any existing subscriber (if there are any) will need to re-subscribe — this is a fresh start, not a rotation." data-confirm-destructive="true">
                        <i class="fa-solid fa-key me-1"></i>Generate new key pair
                    </button>
                </form>
                <small class="text-muted d-block mt-1">Simplest path — one click, no OpenSSL needed.</small>
            </div>
            <div class="col-md-6">
                <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/integrations/push/save'), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                    <input type="hidden" name="action" value="import">
                    <textarea name="privateKeyPaste" class="form-control font-monospace" rows="3" autocomplete="off"
                              placeholder="-----BEGIN EC PRIVATE KEY-----… or a bare base64url scalar"></textarea>
                    <button type="submit" class="btn btn-outline-primary mt-2">
                        <i class="fa-solid fa-file-import me-1"></i>Import pasted key
                    </button>
                </form>
                <small class="text-muted d-block mt-1">
                    Accepts a PEM from <code>openssl ecparam -name prime256v1 -genkey -noout -out vapid.pem</code>
                    (paste the file contents), or the bare private-key string some tools export standalone.
                </small>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Settings</strong></div>
    <div class="card-body">
        <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/integrations/push/save'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-3">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="action" value="save">

            <div class="col-12">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="pushEnabled" name="enabled" value="1" <?php echo $enabled === true ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="pushEnabled">Enable Web Push</label>
                </div>
            </div>

            <div class="col-md-8">
                <label class="form-label">Contact (RFC 8292)</label>
                <input type="text" name="contact" class="form-control font-monospace" maxlength="255"
                       value="<?php echo htmlspecialchars($contact, ENT_QUOTES, 'UTF-8'); ?>" placeholder="mailto:admin@example.org">
                <small class="text-muted">A <code>mailto:</code> or <code>https:</code> URI a push service can use to reach you if this install starts misbehaving.</small>
            </div>

            <div class="col-md-4">
                <label class="form-label">Go-live TTL (seconds)</label>
                <input type="number" name="ttlGolive" class="form-control" min="60" max="86400"
                       value="<?php echo htmlspecialchars($ttlGolive, ENT_QUOTES, 'UTF-8'); ?>">
                <small class="text-muted">Default 900 (15 min) — a stale "we're live" push isn't worth delivering late.</small>
            </div>
            <div class="col-md-4">
                <label class="form-label">Reminder TTL (seconds)</label>
                <input type="number" name="ttlReminder" class="form-control" min="60" max="86400"
                       value="<?php echo htmlspecialchars($ttlReminder, ENT_QUOTES, 'UTF-8'); ?>">
            </div>

            <div class="col-md-4 d-flex align-items-end">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="pushAutoGolive" name="golive_auto" value="1" <?php echo $autoGolive === true ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="pushAutoGolive">Auto-detect go-live (cron)</label>
                </div>
            </div>
            <div class="col-md-4 d-flex align-items-end">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="pushBroadcast" name="reminders_broadcast" value="1" <?php echo $broadcast === true ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="pushBroadcast">Broadcast "starting soon" to everyone who has reminders switched on</label>
                </div>
            </div>

            <div class="col-12">
                <label class="form-label">Push-service host allowlist (SSRF guard)</label>
                <textarea name="endpointHostAllowlist" class="form-control font-monospace small" rows="2"><?php echo htmlspecialchars($allowlist, ENT_QUOTES, 'UTF-8'); ?></textarea>
                <small class="text-muted">Comma-separated bare hostnames. Every subscribe endpoint must suffix-match one of these — add a new browser vendor's push host here if a legitimate subscription is ever rejected.</small>
            </div>

            <div class="col-12">
                <button class="btn btn-primary" type="submit">Save settings</button>
            </div>
        </form>

        <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/integrations/push/test'), ENT_QUOTES, 'UTF-8'); ?>" class="mt-3 pt-3 border-top">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <button class="btn btn-outline-secondary" type="submit" <?php echo $isConfigured === false ? 'disabled' : ''; ?>>
                <i class="fa-solid fa-paper-plane me-1"></i>Send test notification to my devices
            </button>
            <small class="text-muted d-block mt-1">
                Sends to YOUR OWN active subscriptions only. Enable push at <a href="<?php echo htmlspecialchars(Site::url('account/notifications'), ENT_QUOTES, 'UTF-8'); ?>">/account/notifications</a> first, on the device you want to test.
            </small>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Subscriptions on this site</strong></div>
    <div class="card-body">
        <div class="portal-data-list">
            <div class="row py-2 border-bottom">
                <div class="col-6">Will be sent notices — livestream channel</div>
                <div class="col-6 text-end"><?php echo $counts['livestream']; ?></div>
            </div>
            <div class="row py-2 border-bottom">
                <div class="col-6">Will be sent notices — reminders channel</div>
                <div class="col-6 text-end"><?php echo $counts['reminders']; ?></div>
            </div>
            <div class="row py-2 border-bottom">
                <div class="col-6">Will be sent notices — announcements channel <span class="text-muted small">(reserved, no sender yet)</span></div>
                <div class="col-6 text-end"><?php echo $counts['announcements']; ?></div>
            </div>
            <div class="row py-2 border-bottom">
                <div class="col-6">Total devices that will be sent notices</div>
                <div class="col-6 text-end"><?php echo $counts['active']; ?></div>
            </div>
            <div class="row py-2 border-bottom">
                <div class="col-6">
                    Switched on but never sent anything
                    <span class="text-muted small">(no account, from before a sign-in was needed &mdash; the person signs in and switches notices on again from that device &mdash; or the person's account or membership is switched off)</span>
                </div>
                <div class="col-6 text-end"><?php echo $counts['unsent']; ?></div>
            </div>
            <div class="row py-2">
                <div class="col-6">Pruned (dead endpoint — 404/410, or 8+ consecutive failures)</div>
                <div class="col-6 text-end"><?php echo $counts['pruned']; ?></div>
            </div>
        </div>
        <p class="small text-muted mt-2 mb-0">
            Counts only — endpoint URLs and keys are never listed here (they're capability
            credentials, not identifying information worth displaying).
        </p>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
