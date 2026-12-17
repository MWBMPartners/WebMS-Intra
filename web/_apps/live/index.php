<?php
// Path: public_html/live/index.php
/**
 * Livestream — public/member live view. Shows embedded player when a channel
 * is currently scheduled to be live; otherwise shows a countdown to the next
 * scheduled stream.
 *
 * @package   Portal\Livestream
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/273
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\LiveChat;
use Portal\Core\Livestream;
use Portal\Core\Site;
use Portal\Core\WebPush;

Auth::ensureSession();
Auth::requireLogin();

$siteId = Site::id();
$live   = Livestream::currentlyLive($siteId);
$next   = $live === null ? Livestream::nextScheduled($siteId) : null;

$displayName = (string) (App::settings()['livestream']['displayName'] ?? 'Livestream');

$pageTitle   = $displayName;
$pageSection = 'livestream';
$breadcrumbs = ['Dashboard' => Site::url(''), $displayName => ''];
// 🎬 (#1092) Let the page rule admit the player's own host, or the browser
// refuses the frame. Set BEFORE header.php, which reads it. The `custom`
// platform (administrator-written HTML) is NOT covered: its hosts are unknown.
$cspFrameExtra = '';
if ($live !== null && (string) $live['platform'] !== 'custom') {
    $cspFrameExtra = Livestream::frameOriginFor(
        Livestream::embedUrl((string) $live['platform'], (string) ($live['channelOrVideoId'] ?? ''))
    );
}
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex align-items-center mb-3">
    <h1 class="mb-0"><i class="fa-solid fa-tower-broadcast me-2"></i><?php echo htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'); ?></h1>
    <?php if ($live !== null): ?>
        <span class="badge bg-danger ms-3"><i class="fa-solid fa-circle me-1" style="font-size:0.6em;"></i>LIVE NOW</span>
    <?php endif; ?>
</div>

<?php
// 🔔 Viewer opt-in bell (#322) — quiet, one-line "get notified" widget.
// Hidden entirely when Web Push is unconfigured (WebPush::publicKey()
// returns '' — push-subscribe.js also self-hides in that case, this just
// avoids the extra <script> request for nothing).
$livePushPublicKey = WebPush::publicKey();
if ($livePushPublicKey !== ''):
?>
<div class="mb-3" data-push-optin
     data-vapid-key="<?php echo htmlspecialchars($livePushPublicKey, ENT_QUOTES, 'UTF-8'); ?>"
     data-channels="livestream"></div>
<script src="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/js/push-subscribe.js'), ENT_QUOTES, 'UTF-8'); ?>" defer></script>
<?php endif; ?>

<?php if ($live !== null):
    $override = trim((string) ($live['embedHtmlOverride'] ?? ''));
    $platform = (string) $live['platform'];
    $vid      = (string) ($live['channelOrVideoId'] ?? '');
    $url      = $platform === 'custom' ? null : Livestream::embedUrl($platform, $vid);
?>
    <div class="card mb-3">
        <div class="card-body p-0">
            <div class="ratio ratio-16x9">
                <?php if ($platform === 'custom' && $override !== ''):
                    // Custom embeds are admin-authored HTML; only injected when the
                    // platform is explicitly 'custom' (controlled in /admin/livestream).
                    echo $override;
                elseif ($url !== null): ?>
                    <iframe src="<?php echo htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); ?>"
                            title="<?php echo htmlspecialchars((string) $live['name'], ENT_QUOTES, 'UTF-8'); ?>"
                            frameborder="0"
                            allow="autoplay; encrypted-media; picture-in-picture"
                            allowfullscreen></iframe>
                <?php else: ?>
                    <div class="d-flex align-items-center justify-content-center bg-light text-muted">Stream unavailable.</div>
                <?php endif; ?>
            </div>
        </div>
        <div class="card-footer small text-muted">
            <?php echo htmlspecialchars((string) $live['name'], ENT_QUOTES, 'UTF-8'); ?>
            &middot;
            <?php echo htmlspecialchars((string) $live['platform'], ENT_QUOTES, 'UTF-8'); ?>
        </div>
    </div>
<?php elseif ($next !== null):
    $nextAt = (string) $next['nextAt'];
    $when   = strtotime($nextAt) ?: null;
?>
    <div class="card mb-3">
        <div class="card-body text-center py-5">
            <i class="fa-regular fa-clock fa-2x text-secondary mb-3"></i>
            <h4>No stream right now.</h4>
            <p class="text-secondary mb-1">Next scheduled stream:</p>
            <p class="lead mb-2">
                <strong><?php echo htmlspecialchars((string) $next['name'], ENT_QUOTES, 'UTF-8'); ?></strong>
            </p>
            <?php if ($when !== null): ?>
                <p class="mb-3 text-muted">
                    <?php echo htmlspecialchars(date('l, j F Y · H:i', $when), ENT_QUOTES, 'UTF-8'); ?>
                </p>
                <div class="d-inline-block px-4 py-3 bg-body-tertiary rounded">
                    <span class="fs-3 fw-bold" id="ls-countdown" data-target="<?php echo htmlspecialchars($nextAt, ENT_QUOTES, 'UTF-8'); ?>">--:--:--</span>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
    (function () {
        var el = document.getElementById('ls-countdown');
        if (el === null) { return; }
        var target = Date.parse(el.getAttribute('data-target'));
        if (isNaN(target) === true) { return; }
        function pad(n) { return n < 10 ? '0' + n : String(n); }
        function tick() {
            var diff = Math.max(0, Math.floor((target - Date.now()) / 1000));
            var d = Math.floor(diff / 86400);
            var h = Math.floor((diff % 86400) / 3600);
            var m = Math.floor((diff % 3600) / 60);
            var s = diff % 60;
            el.textContent = (d > 0 ? d + 'd ' : '') + pad(h) + ':' + pad(m) + ':' + pad(s);
            if (diff === 0) { window.location.reload(); }
        }
        tick();
        setInterval(tick, 1000);
    })();
    </script>
<?php else: ?>
    <div class="alert alert-info">
        No livestream channels are configured.
        <?php if (App::isAdmin() === true): ?>
            <a href="<?php echo htmlspecialchars(Site::url('admin/livestream'), ENT_QUOTES, 'UTF-8'); ?>">Configure now →</a>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php
// 💬 Viewer chat widget injection (#313 Phase 2 / #317 Phase 2).
//    The widget binds to a specific eventID supplied via ?eventID=N. The host
//    shares the URL with the bound eventID when going live for that event.
//    Chat is gated server-side by chat.enabled + api.livechat.*.enabled,
//    LiveChat::eventOpenToViewer() and the sessionToken-exists guard against
//    tblLivestreamSessions; this PHP block just emits a div + the loader
//    script, defensively side-effect-free if the eventID is missing or
//    invalid.
$widgetEventId = (int) ($_GET['eventID'] ?? 0);
if ($widgetEventId > 0) {
    // 👁️ The chat box appears only for an event this viewer may see:
    //    LiveChat::eventOpenToViewer(), the same test the chat's own
    //    endpoints make, so the page and the endpoints cannot disagree.
    //
    //    WHAT WAS WRONG (12 October 2026): the look-up that used to be here
    //    tested the organisation, "not deleted" and the draft rule (#503), and
    //    nothing about the VIEWER. This page asks only for a sign-in. So
    //    whether the box appeared told any signed-in account, a member of a
    //    different organisation included, which INTERNAL event numbers exist.
    //
    //    The draft rule of #503 is kept: it is inside the helper, which
    //    decides the viewer's rights before its look-up, so a refused event,
    //    a deleted one and a number that matches nothing are all the same
    //    empty result and take the same path here (no box).
    //
    //    The last argument is FALSE here and true in the four endpoints.
    //    This is a page a person opens (from a bookmark, or a link in an
    //    email), not a request another page makes, so "was it made by one of
    //    the portal's own pages?" is the wrong question for it. It only
    //    decides whether to draw the box and writes nothing; every request
    //    the box then makes is judged by the endpoints with true.
    $eventOk = LiveChat::eventOpenToViewer($mysqli, $siteId, $widgetEventId, false);
    if ($eventOk === true): ?>
    <div class="mt-3" data-livechat-widget data-event-id="<?php echo (int) $widgetEventId; ?>"></div>
    <script src="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/js/livechat-widget.js'), ENT_QUOTES, 'UTF-8'); ?>" defer></script>
<?php endif;
}
?>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
