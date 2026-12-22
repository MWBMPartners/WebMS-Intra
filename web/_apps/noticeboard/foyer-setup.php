<?php
// Path: _apps/noticeboard/foyer-setup.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — setting up the foyer screen 📺 (#493, package P2b; D-086)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/foyer/setup. Shows the organisation's secret foyer
 * link and its QR code, makes or replaces the link, and sets what the screen
 * shows.
 *
 * WHO MAY DO WHAT
 * ---------------
 *   - see, make and replace the link: whoever manages the noticeboard — the
 *     board's own gate, `App::isSiteAdmin()` (api/noticeboard/save.php);
 *   - choose what this organisation's screen shows: its global administrator
 *     (`App::isSiteRootAdmin()`), within what the installation permits;
 *   - choose what the installation permits: a global administrator of the
 *     whole installation (`App::isRootAdmin()`).
 * The last two follow D-086 ("the installation's global administrator sets
 * what is permitted, and an organisation's global administrator chooses
 * within that") and P1's rule card, which splits the same two levels.
 *
 * THE QR CODE IS DRAWN INTO THE PAGE (`Qr::dataUri()`), never fetched from an
 * address: the link is a secret, and an address ends up in logs (#623).
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\NoticeboardFoyer;
use Portal\Core\PortalAddress;
use Portal\Core\Qr;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

if (App::isSiteAdmin() === false) {
    Router::renderError(403);
    return;
}

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$self   = Site::url('noticeboard/foyer/setup');
$esc    = static fn (?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $finish = static function (string $message, string $type) use ($self): never {
        $_SESSION['flash_msg']  = $message;
        $_SESSION['flash_type'] = $type;
        header('Location: ' . $self);
        exit();
    };
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $finish('Invalid or expired form token. Nothing was changed. Please try again.', 'danger');
    }
    $action = is_string($_POST['action'] ?? null) === true ? $_POST['action'] : '';
    $value  = is_string($_POST['value'] ?? null) === true ? $_POST['value'] : '';

    if ($action === 'replace') {
        $had = NoticeboardFoyer::tokenFor($mysqli, $siteId) !== null;
        // Replacing a link switches off every screen using it, so it needs the
        // second step's "yes". Asked here too, not only by hiding the button.
        if ($had === true && ($_POST['confirmed'] ?? '') !== '1') {
            header('Location: ' . $self . '?confirm=new-link');
            exit();
        }
        NoticeboardFoyer::replaceToken($mysqli, $siteId);
        Logger::activity($had === true ? 'NoticeboardFoyerLinkReplaced' : 'NoticeboardFoyerLinkMade',
            'The noticeboard foyer screen link for organisation ' . $siteId . ' was ' . ($had === true ? 'replaced; the old link no longer works.' : 'made.'),
            $userId > 0 ? $userId : null);
        $finish($had === true ? 'A new link was made. The old one no longer works: open the new one on the foyer screen.' : 'The foyer screen link was made.', 'success');
    }
    if ($action === 'screen') {
        // 🎞️ #1257 (B1): how the screen plays. Seconds is refused with the reason when it is not 6 to 30, never shortened.
        if (NoticeboardFoyer::tokenFor($mysqli, $siteId) === null) {
            $finish('Make the screen\'s link first. Nothing was changed.', 'danger');
        }
        $judged = NoticeboardFoyer::judgeSeconds($_POST['seconds'] ?? null);
        if (isset($judged['error']) === true) {
            Logger::activity('NoticeboardFoyerPlayRefused', 'The foyer screen\'s seconds per slide for organisation ' . $siteId . ' were refused.', $userId > 0 ? $userId : null);
            $finish($judged['error'], 'danger');
        }
        $qr = ($_POST['showQr'] ?? '') === '1';
        NoticeboardFoyer::saveScreenSettings($mysqli, $siteId, null, $judged['seconds'], $qr);
        Logger::activity('NoticeboardFoyerPlaySaved', 'The foyer screen of organisation ' . $siteId . ' now shows each slide for ' . $judged['seconds'] . ' seconds, '
            . ($qr === true ? 'with' : 'without') . ' a corner QR code.', $userId > 0 ? $userId : null);
        $finish('Saved: each slide shows for ' . $judged['seconds'] . ' seconds, ' . ($qr === true ? 'with' : 'without') . ' a corner QR code.', 'success');
    }
    if ($action === 'organisation') {
        $out = NoticeboardFoyer::saveForOrganisation($mysqli, $siteId, $value, App::isSiteRootAdmin());
    } elseif ($action === 'installation') {
        $out = NoticeboardFoyer::saveForInstallation($mysqli, $value, App::isRootAdmin());
    } else {
        $finish('That form was not recognised. Nothing was changed.', 'danger');
    }
    Logger::activity($out['saved'] === true ? 'NoticeboardFoyerChoiceSaved' : 'NoticeboardFoyerChoiceRefused',
        'What the noticeboard foyer screen shows, for ' . ($action === 'installation' ? 'the whole installation' : 'organisation ' . $siteId)
        . ': ' . $out['message'], $userId > 0 ? $userId : null);
    $finish($out['message'], $out['type']);
}

$token     = NoticeboardFoyer::tokenFor($mysqli, $siteId);
$link      = $token === null ? '' : PortalAddress::forPage('noticeboard/foyer?token=' . $token, $siteId);
$permitted = NoticeboardFoyer::permitted($mysqli);
$shows     = NoticeboardFoyer::showsFor($mysqli, $siteId);
$play      = $token === null ? ['seconds' => NoticeboardFoyer::SLIDE_DEFAULT, 'qr' => false] : NoticeboardFoyer::screenSettings($mysqli, $token);
$nonce     = App::cspNonce();

$pageTitle   = 'Noticeboard: foyer screen';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Foyer screen' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3">
    <h1 class="h3 mb-2"><i class="fa-solid fa-tv me-2"></i>Noticeboard: the foyer screen</h1>
    <p class="text-muted">
        A screen in your building can play the noticeboard's posters full-screen, one after another, with nobody
        signed in. Open the link below on that screen (or scan its QR code with it). Anybody who has the link can see
        the screen, so keep it to the screens it is for; if it reaches somebody it should not, make a new one and the
        old one stops working at once.
    </p>

    <?php if (isset($_SESSION['flash_msg']) === true): ?>
        <div class="alert alert-<?php echo $esc((string) ($_SESSION['flash_type'] ?? 'info')); ?>" role="alert"><?php echo $esc((string) $_SESSION['flash_msg']); ?></div>
        <?php unset($_SESSION['flash_msg'], $_SESSION['flash_type']); ?>
    <?php endif; ?>

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h5">The link</h2>
            <?php if ($token === null): ?>
                <p>There is no foyer screen link yet.</p>
            <?php else: ?>
                <p class="mb-2"><code id="foyer-link" class="text-break"><?php echo $esc($link); ?></code></p>
                <p class="mb-2">
                    <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc($link); ?>" target="_blank" rel="noopener noreferrer" id="foyer-preview">Preview the screen <span class="visually-hidden">(opens in a new tab)</span></a>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="foyer-copy">Copy link</button>
                    <span class="small text-muted" id="foyer-copy-said" role="status" aria-live="polite"></span>
                </p>
                <img src="<?php echo $esc(Qr::dataUri($link)); ?>" alt="QR code for the foyer screen link" width="180" height="180" class="mb-2">
            <?php endif; ?>
            <?php if ($token !== null && ($_GET['confirm'] ?? '') !== 'new-link'): ?>
                <p class="mt-2 mb-0"><a class="btn btn-outline-primary btn-sm" href="<?php echo $esc($self . '?confirm=new-link'); ?>">Make a new link</a></p>
            <?php else: ?>
                <?php if ($token !== null): ?>
                    <div class="alert alert-warning mt-2 mb-2" id="foyer-confirm">
                        Every screen using the old link will stop showing posters until it is given the new one.
                        <strong>Make a new link?</strong>
                    </div>
                <?php endif; ?>
                <form method="post" action="<?php echo $esc($self); ?>" class="mt-2">
                    <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                    <input type="hidden" name="action" value="replace">
                    <?php if ($token !== null): ?><input type="hidden" name="confirmed" value="1"><?php endif; ?>
                    <button type="submit" class="btn btn-outline-primary btn-sm"><?php echo $token === null ? 'Make a link' : 'Yes, make a new link'; ?></button>
                    <?php if ($token !== null): ?><a class="btn btn-link btn-sm" href="<?php echo $esc($self); ?>">Keep the current link</a><?php endif; ?>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($token !== null): ?>
    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h5">How the screen plays</h2>
            <form method="post" action="<?php echo $esc($self); ?>" id="foyer-play">
                <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                <input type="hidden" name="action" value="screen">
                <div class="mb-2">
                    <label class="form-label" for="foyer-seconds">Seconds on each slide</label>
                    <input class="form-control" style="max-width:8rem" type="number" min="<?php echo (int) NoticeboardFoyer::SLIDE_MIN; ?>" max="<?php echo (int) NoticeboardFoyer::SLIDE_MAX; ?>" step="1" name="seconds" id="foyer-seconds" value="<?php echo (int) $play['seconds']; ?>" required>
                    <div class="form-text">From <?php echo (int) NoticeboardFoyer::SLIDE_MIN; ?> to <?php echo (int) NoticeboardFoyer::SLIDE_MAX; ?>. A video slide always plays to its end first.</div>
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" name="showQr" value="1" id="foyer-qr"<?php echo $play['qr'] === true ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="foyer-qr">Show a small QR code in the corner for notices that are already on the public website, so people can open them on their phone. Members-only notices never get one.</label>
                </div>
                <button type="submit" class="btn btn-primary btn-sm">Save</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h5">What the screen shows</h2>
            <p>
                Now: <strong id="foyer-shows"><?php echo $shows === 'all' ? 'every poster on the noticeboard' : 'only posters on the public website'; ?></strong>.
                <?php if ($permitted === 'public'): ?>
                    This installation permits public posters only, because anybody walking in can read the screen.
                <?php endif; ?>
            </p>
            <?php if ($permitted === 'either' && App::isSiteRootAdmin() === true): ?>
                <form method="post" action="<?php echo $esc($self); ?>" class="mb-2">
                    <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                    <input type="hidden" name="action" value="organisation">
                    <div class="form-check"><input class="form-check-input" type="radio" name="value" value="public" id="shows-public"<?php echo $shows === 'public' ? ' checked' : ''; ?>><label class="form-check-label" for="shows-public">Only posters on the public website</label></div>
                    <div class="form-check"><input class="form-check-input" type="radio" name="value" value="all" id="shows-all"<?php echo $shows === 'all' ? ' checked' : ''; ?>><label class="form-check-label" for="shows-all">Every poster on the noticeboard, including ones not on the public website</label></div>
                    <button type="submit" class="btn btn-primary btn-sm mt-2">Save</button>
                </form>
            <?php elseif ($permitted === 'either'): ?>
                <p class="small text-muted">Your organisation's global administrator can choose this.</p>
            <?php endif; ?>
            <?php if (App::isRootAdmin() === true): ?>
                <hr>
                <h3 class="h6">For the whole installation</h3>
                <form method="post" action="<?php echo $esc($self); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                    <input type="hidden" name="action" value="installation">
                    <div class="form-check"><input class="form-check-input" type="radio" name="value" value="public" id="permit-public"<?php echo $permitted === 'public' ? ' checked' : ''; ?>><label class="form-check-label" for="permit-public">Every organisation's screen shows public posters only</label></div>
                    <div class="form-check"><input class="form-check-input" type="radio" name="value" value="either" id="permit-either"<?php echo $permitted === 'either' ? ' checked' : ''; ?>><label class="form-check-label" for="permit-either">Each organisation chooses: public posters only, or every poster</label></div>
                    <button type="submit" class="btn btn-primary btn-sm mt-2">Save</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php if ($token !== null): ?>
<script nonce="<?php echo $esc($nonce); ?>">
(function () {
    // Copy the screen's link (only the page's own text is copied; nothing is sent anywhere).
    var button = document.getElementById('foyer-copy');
    var said = document.getElementById('foyer-copy-said');
    var link = document.getElementById('foyer-link');
    if (!button || !link) { return; }
    button.addEventListener('click', function () {
        var text = link.textContent || '';
        var done = function (ok) { if (said) { said.textContent = ok ? 'Link copied.' : 'Could not copy: select the link and copy it.'; } };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
        } else { done(false); }
    });
})();
</script>
<?php endif; ?>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
