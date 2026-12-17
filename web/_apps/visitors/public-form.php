<?php
// Path: public_html/visitors/public-form.php
/**
 * Visitor Tracking — public self-capture form at /visit.
 *
 * Renders WITHOUT login when visitors.public_capture_enabled = '1'.
 *
 * CLOSED TO THE PUBLIC UNTIL A ROBOT CHECK IS SET UP (16 December 2026, by the
 * same reasoning as the event-suggestion form's D-240). With no bot check the
 * form stored anything any program posted to it, and every row is personal
 * details the follow-up team must then deal with. The rule is the setting
 * `visitors.public_capture_needs_robot_check`: anything but '0', including no
 * row at all, means a bot check is required. '0' opens the form without one.
 *
 * WHILE THE BOT CHECK'S KEYS CANNOT BE READ this form is CLOSED (#497; the
 * owner's decision of 13 September 2026 that public forms are refused then).
 * The page says so in Captcha::closedNotice()'s words and draws no form.
 * WHAT WAS HERE until 13 October 2026: the form was drawn as usual, and
 * sending it answered "Verification failed, please try again", which
 * blamed the visitor for something no number of tries could put right.
 *
 * While a bot check IS working this page draws its widget. It drew none until
 * 16 December 2026, so with a bot check set up sending the form was refused
 * every time.
 *
 * @package   Portal\Visitors
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/258
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Captcha;
use Portal\Core\Site;
use Portal\Core\VisitorNotice;

// 🪞 Start a session even for anonymous visitors so we can issue + verify
//    a CSRF token. The form is captcha-gated for bot protection AND
//    CSRF-gated for state-changing intent (#281 security review).
Auth::ensureSession();

$siteId = Site::id();
$enabled = (string) (App::settings()['visitors']['public_capture_enabled'] ?? '0') === '1';

if ($enabled === false) {
    http_response_code(404);
    exit('Not found');
}

$flash = '';
$flashType = 'info';

// 🚫 Closed while the bot check's keys cannot be read (see the file header).
//    Asked before anything is read from the form, so nothing a visitor typed
//    is looked at or stored. method_exists(), because files reach a shared
//    host one at a time and this one may arrive before Captcha.php does.
$closedNotice = method_exists('Portal\\Core\\Captcha', 'closedNotice') === true ? \Portal\Core\Captcha::closedNotice() : '';
if ($closedNotice === ''
    && (string) (App::settings()['visitors']['public_capture_needs_robot_check'] ?? '1') !== '0'
    && Captcha::isConfigured() === false) {
    // Public words: nothing about settings or what is missing.
    $closedNotice = 'This form cannot be sent at the moment. Please speak to somebody at the welcome desk, or get in touch another way.';
}

if ($closedNotice !== '') {
    $flash = $closedNotice;
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 🛡️ CSRF — even for anonymous visitors, we issue a session-scoped
    //    token so the POST proves it came from a form we rendered.
    // A request chooses the TYPE of what it sends (#509): text or nothing.
    $posted = static function (string $key): string {
        $value = $_POST[$key] ?? '';
        return is_string($value) === true ? trim($value) : '';
    };
    if (Auth::verifyCsrf($posted('csrf_token')) === false) {
        $flash = 'Form expired — please reload the page and try again.';
        $flashType = 'danger';
    } else {
        $name  = $posted('fullName');
        $email = $posted('email');
        $phone = $posted('phone');
        $notes = $posted('notes');

    // 🛡️ Captcha — uses existing portal captcha if configured.
    $captchaOk = true;
    if (class_exists('Portal\\Core\\Captcha') === true
        && method_exists('Portal\\Core\\Captcha', 'verify') === true
    ) {
        $captchaOk = \Portal\Core\Captcha::verify($_POST, 'visitor-form');
    }

    if ($name === '' || ($email === '' && $phone === '')) {
        $flash = 'Please give your name and at least one of email/phone.';
        $flashType = 'danger';
    } elseif ($captchaOk === false) {
        $flash = 'Verification failed — please try again.';
        $flashType = 'danger';
    } else {
        try {
            $db = App::db();
            $source = 'public-form';
            $em = $email !== '' ? $email : null;
            $ph = $phone !== '' ? $phone : null;
            $nt = $notes !== '' ? $notes : null;
            $stmt = $db->prepare(
                'INSERT INTO tblVisitor (siteID, fullName, email, phone, source, notes) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('isssss', $siteId, $name, $em, $ph, $source, $nt);
            $stmt->execute();
            $stmt->close();
            // After the row is stored, so nobody is told about a visitor who
            // is not there. It never throws.
            VisitorNotice::formSent($siteId);
            // 💬 Chat alerts: a count only, no name. Never throws, sends after the page ends.
            \Portal\Core\ChatAlerts::notify('visitor.waiting', ['count' => 1], $siteId);
            $flash = 'Thanks! Someone will be in touch within the next week.';
            $flashType = 'success';
        } catch (\Throwable $e) {
            $flash = 'Sorry — something went wrong. Please try again later.';
            $flashType = 'danger';
        }
        }
    }
}

// 🏢 The organisation's own name, as the top bar shows it. `site.name` alone is
//    seeded as "Portal" and the installer never writes it.
$portalName = htmlspecialchars((string) (Site::branding('name') ?? App::settings('site.name') ?? 'our portal'), ENT_QUOTES, 'UTF-8');
$csrfToken  = Auth::csrfToken();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Welcome — <?php echo $portalName; ?></title>
    <?php
    // 🔗 #569 — the description, canonical address and preview card.
    //    This page prints its own <head>, so it includes the shared
    //    file itself rather than inheriting it from header.php.
    $pageTitle       = 'Welcome';
    $pageDescription = 'Tell us you visited, and how we can keep in touch.';
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'head-meta.php';
    ?>

<style>
:root{--bg:#f7f8fa;--surface:#fff;--text:#1b2330;--muted:#6b7280;--border:#e5e7eb;--primary:#5e6ad2;}
@media (prefers-color-scheme: dark){:root{--bg:#0f1115;--surface:#161a22;--text:#e8eaf0;--muted:#9aa3b2;--border:#2c3441;}}
body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:var(--bg);color:var(--text);margin:0;padding:2rem 1rem;}
.card{max-width:480px;margin:0 auto;background:var(--surface);border:1px solid var(--border);border-radius:.75rem;padding:1.5rem;}
h1{margin-top:0;}
label{display:block;font-size:.875rem;margin:.75rem 0 .25rem;}
input,textarea{width:100%;padding:.5rem;border:1px solid var(--border);border-radius:.375rem;background:var(--surface);color:var(--text);box-sizing:border-box;}
button{margin-top:1rem;padding:.625rem 1.25rem;background:var(--primary);color:#fff;border:none;border-radius:.375rem;font-weight:500;cursor:pointer;}
.privacy{font-size:.8125rem;color:var(--muted);margin:1rem 0 0;}
.privacy a{color:inherit;}
.flash{padding:.5rem;border-radius:.375rem;margin-bottom:1rem;}
.flash-success{background:#d1fae5;color:#065f46;}
.flash-danger{background:#fee2e2;color:#991b1b;}
.flash-info{background:#dbeafe;color:#1e40af;}
</style>
<?php if ($closedNotice === ''): echo Captcha::scriptTag(); endif; ?>
</head>
<body>
<div class="card">
    <h1>Welcome to <?php echo $portalName; ?></h1>
    <p>Glad to have you visit. Share a quick way to reach you and we'll be in touch.</p>
    <?php if ($flash !== ''): ?>
        <div class="flash flash-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flash, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>
    <?php if ($flashType !== 'success' && $closedNotice === ''): ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <label for="visitor-name">Your name</label>
            <input type="text" id="visitor-name" name="fullName" required maxlength="255" autocomplete="name">
            <label for="visitor-email">Email</label>
            <input type="email" id="visitor-email" name="email" maxlength="255" autocomplete="email">
            <label for="visitor-phone">Phone</label>
            <input type="tel" id="visitor-phone" name="phone" maxlength="50" autocomplete="tel">
            <label for="visitor-notes">Anything you'd like us to know? (optional)</label>
            <textarea id="visitor-notes" name="notes" rows="3"></textarea>
            <?php echo Captcha::widget(); ?>
            <p class="privacy">What you type here is seen by the administrators and the people who look after visitors at <?php echo $portalName; ?>. <a href="<?php echo htmlspecialchars(Site::url('privacy'), ENT_QUOTES, 'UTF-8'); ?>">How we look after your details</a></p>
            <button type="submit">Send</button>
        </form>
    <?php endif; ?>
</div>
</body>
</html>
