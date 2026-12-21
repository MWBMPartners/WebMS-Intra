<?php
// Path: public_html/rota/feed-save.php
/**
 * -----------------------------------------------------------------------------
 * Rota — make, replace or stop my duties calendar link 🔑 (#1263 M19, D-272)
 * -----------------------------------------------------------------------------
 * POST only, signed in, with the form token. A new link is shown in the answer
 * to THIS request and nowhere else (not in the session, not after a redirect,
 * not to an administrator): the page that makes it is the only time it can be
 * read. Stopping redirects back with a message.
 *
 * @package   Portal\Rota
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1263
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\PortalAddress;
use Portal\Core\Qr;
use Portal\Core\RotaFeed;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$db     = App::db();
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ' . Site::url('rota'), true, 303);
    exit();
}

$back = static function (string $message, string $type): never {
    $_SESSION['rota_flash']      = $message;
    $_SESSION['rota_flash_type'] = $type;
    header('Location: ' . Site::url('rota'), true, 303);
    exit();
};

if (Auth::verifyCsrf(is_string($_POST['csrf_token'] ?? null) === true ? $_POST['csrf_token'] : '') === false) {
    $back('Your form had expired, so nothing was changed. Please try again.', 'warning');
}

$action = is_string($_POST['action'] ?? null) === true ? $_POST['action'] : '';

if ($action === 'stop') {
    if (RotaFeed::stop($db, $siteId, $userId) === false) {
        $back('Your link could not be stopped. Please try again.', 'danger');
    }
    Logger::activity('RotaFeedStopped', 'A member stopped their duties calendar link');
    $back('Your duties calendar link has been stopped. Any calendar still using it will stop updating.', 'success');
}

if ($action !== 'make') {
    $back('That was not something this page can do.', 'warning');
}

$plain = RotaFeed::make($db, $siteId, $userId);
if ($plain === '') {
    $back('Your link could not be made. Please try again.', 'danger');
}
Logger::activity('RotaFeedMade', 'A member made a new duties calendar link');

// 🔐 Shown here, once. The picture is drawn into the page, never fetched (#623).
$feedUrl = PortalAddress::forPage('rota.ics?token=' . $plain, $siteId);

$pageTitle   = 'Your duties calendar link';
$pageSection = 'rota';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Duty Roster' => Site::url('rota'), 'Calendar link' => ''];
header('Cache-Control: no-store');
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-calendar-arrow-down me-2"></i>Your duties calendar link</h1>
<div class="alert alert-success" role="status">
    <strong>Copy this address now. It will not be shown again.</strong>
    <div class="mt-2"><code style="word-break:break-all;" data-rota-feed-link><?php echo htmlspecialchars($feedUrl, ENT_QUOTES, 'UTF-8'); ?></code></div>
    <div class="row g-3 mt-2">
        <div class="col-md-8">
            <p class="small mb-0">In Google Calendar, Apple Calendar or Outlook, add a calendar "from a web address" and paste it. Anyone who has this address can see your duties, so do not share it. If it gets out, make a new link: the old one stops working at once.</p>
        </div>
        <div class="col-md-4 text-center">
            <p class="small text-muted mb-1">Scan on a phone:</p>
            <img src="<?php echo htmlspecialchars(Qr::dataUri($feedUrl), ENT_QUOTES, 'UTF-8'); ?>" alt="QR code of your duties calendar link" style="max-width:160px">
        </div>
    </div>
</div>
<p><a class="btn btn-outline-secondary btn-sm" href="<?php echo htmlspecialchars(Site::url('rota'), ENT_QUOTES, 'UTF-8'); ?>">Back to the Duty Roster</a></p>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
