<?php
// Path: public_html/projects/pledge.php
/**
 * Projects — pledge handler (public). Logged-in users auto-attribute;
 * anonymous users go through captcha. Pledges land unfulfilled —
 * /projects/fulfil flips them once payment arrives.
 *
 * @package   Portal\Projects
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/267
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Captcha;
use Portal\Core\Projects;
use Portal\Core\Site;

Auth::ensureSession();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$db     = App::db();
$siteId = Site::id();
$slug   = (string) ($_POST['slug'] ?? '');

$project = null;
$stmt = $db->prepare('SELECT projectID, status, `currency`, `endsAt` FROM tblProject WHERE siteID = ? AND slug = ? AND isPublic = 1 LIMIT 1');
if ($stmt !== false) {
    $stmt->bind_param('is', $siteId, $slug);
    $stmt->execute();
    $project = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}
if ($project === null || (string) $project['status'] !== 'active' || Projects::hasEnded($project['endsAt'] !== null ? (string) $project['endsAt'] : null) === true) {
    $_SESSION['flash_msg']  = 'Project not accepting pledges.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('projects/view') . '?slug=' . urlencode($slug));
    exit();
}

$donorId = Auth::check() === true ? (int) ($_SESSION['user_id'] ?? 0) : null;

// With no "are you a person" check set up, a visitor's pledge would be open to
// any script: pledging then needs an account (F6). Captcha::verify() answers
// yes when nothing is configured, so it cannot be the thing that refuses.
if ($donorId === null && Projects::visitorsMayPledge() === false) {
    $_SESSION['flash_msg']  = 'Please sign in to pledge. Nothing was pledged.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('projects/view') . '?slug=' . urlencode($slug));
    exit();
}

// Anonymous submissions must clear captcha.
if ($donorId === null && Captcha::verify($_POST, 'pledge') === false) {
    $_SESSION['flash_msg']  = 'Captcha failed — please try again.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('projects/view') . '?slug=' . urlencode($slug));
    exit();
}

// 💷 Read by the ONE converter, Currency::parseAmount() (#1004), in the
//    PROJECT's currency, which the pledge is stored in (D-139). It used to
//    strip everything but figures and points and go through a float, so
//    "1e5" was pledged as 15.00, "-5" as 5.00, and an absurd figure wrapped.
$amountRaw   = $_POST['amount'] ?? '';
$amountPence = \Portal\Core\Currency::parseAmount(is_string($amountRaw) === true ? $amountRaw : '', (string) ($project['currency'] ?? ''));
if (is_string($amountPence) === true) {
    $_SESSION['flash_msg']  = $amountPence . ' Nothing was pledged.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('projects/view') . '?slug=' . urlencode($slug));
    exit();
}
if ($amountPence < 100) {
    $_SESSION['flash_msg']  = 'Minimum pledge is 1.00.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('projects/view') . '?slug=' . urlencode($slug));
    exit();
}

$donorName  = trim((string) ($_POST['donorName'] ?? ''));
$donorEmail = trim((string) ($_POST['donorEmail'] ?? ''));
if ($donorEmail !== '' && filter_var($donorEmail, FILTER_VALIDATE_EMAIL) === false) {
    $donorEmail = '';
}
$isAnon  = isset($_POST['isAnonymous']) === true ? 1 : 0;
$message = trim((string) ($_POST['message'] ?? ''));
if (mb_strlen($message) > 500) {
    $message = mb_substr($message, 0, 500);
}

$projectId = (int) $project['projectID'];
$stmt = $db->prepare(
    // 💷 A pledge is in its PROJECT's currency, kept on the row (D-139).
    'INSERT INTO tblProjectPledge (projectID, donorID, donorName, donorEmail, amountPence, isAnonymous, message, `currency`) '
    . 'VALUES (?, ?, ?, ?, ?, ?, ?, (SELECT `p`.`currency` FROM `tblProject` `p` WHERE `p`.`projectID` = ?))'
);
if ($stmt !== false) {
    $nameOrNull  = $donorId === null && $donorName !== '' ? $donorName : null;
    $emailOrNull = $donorId === null && $donorEmail !== '' ? $donorEmail : null;
    $stmt->bind_param('iissiisi', $projectId, $donorId, $nameOrNull, $emailOrNull, $amountPence, $isAnon, $message, $projectId);
    $stmt->execute();
    $stmt->close();
}

$_SESSION['flash_msg']  = 'Thank you — your pledge has been recorded.';
$_SESSION['flash_type'] = 'success';
header('Location: ' . Site::url('projects/view') . '?slug=' . urlencode($slug));
exit();
