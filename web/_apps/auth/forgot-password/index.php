<?php
// Path: apps/auth/forgot-password/index.php
/**
 * -----------------------------------------------------------------------------
 * Forgot Password Page 🔓
 * -----------------------------------------------------------------------------
 * Displays a simple form asking for the user's email address.  On submission
 * the save handler generates a time-limited reset token and emails a link
 * (when the Mailer is configured).  The page always shows the same generic
 * confirmation message to prevent email-address enumeration.
 *
 * Standalone layout (no header/footer templates) — like the login page.
 * -----------------------------------------------------------------------------
 * @package    Portal\Auth
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2025-2026 MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version    0.2.1
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use Portal\Core\Asset;
use Portal\Core\Auth;
use Portal\Core\Captcha;
use Portal\Core\Site;

// -----------------------------------------------------------------------------
// 1. 🔀 If already logged in, redirect to account page
// -----------------------------------------------------------------------------

if (Auth::check() === true) {
    header('Location: ' . Site::url('account'), true, 302);
    exit();
}

// -----------------------------------------------------------------------------
// 2. 📨 Check for flash message from save handler
// -----------------------------------------------------------------------------

$sent = (isset($_GET['sent']) === true && $_GET['sent'] === '1');

// 💬 Why the form came back blank, when it did (#1263 F1). The save page sends
//    a FIXED code, never free text: `captcha` (the robot check failed) or
//    `expired` (the form's security token had gone stale). Anything else is
//    ignored. Neither says anything about whether an address has an account,
//    so this cannot be used to find out who is a member.
$problem = '';
if (isset($_GET['err']) === true && is_string($_GET['err']) === true) {
    if ($_GET['err'] === 'captcha') {
        $problem = t('auth.forgot_err_captcha');
    } elseif ($_GET['err'] === 'expired') {
        $problem = t('auth.forgot_err_expired');
    }
}

// -----------------------------------------------------------------------------
// 3. 🎨 Render page
// -----------------------------------------------------------------------------
?>
<!doctype html>
<html lang="<?php echo htmlspecialchars(\Portal\Core\I18n::locale(), ENT_QUOTES, 'UTF-8'); ?>" dir="<?php echo \Portal\Core\I18n::dir(); ?>" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo htmlspecialchars(t('auth.forgot_password_title'), ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo htmlspecialchars($SETTINGS['site']['name'] ?? 'Portal', ENT_QUOTES, 'UTF-8'); ?></title>
    <?php
    // 🔗 #569 — the description, canonical address and preview card.
    //    This page prints its own <head>, so it includes the shared
    //    file itself rather than inheriting it from header.php.
    $pageTitle       = t('auth.forgot_password_title');
    $pageDescription = t('auth.forgot_page_description');
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'head-meta.php';
    ?>


    <!-- 🎨 Stylesheets (CDN with local fallback) -->
    <?php echo Asset::bootstrapCss(\Portal\Core\I18n::isRtl()); ?>
    <?php echo Asset::fontAwesomeCss(); ?>
    <?php echo Asset::portalCss(); ?>

    <!-- 🌙 Prevent FOUC: apply the saved theme (light, dark or follow the system) before first paint -->
    <?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'auth-theme-script.php'; ?>

    <!-- 🤖 Captcha script (if configured) -->
    <?php echo Captcha::scriptTag(); ?>

</head>
<body class="d-flex align-items-center justify-content-center min-vh-100 py-4">
<div class="card shadow p-4" style="min-width:min(320px,100%);max-width:420px;width:100%;">

    <!-- 🏷️ Header -->
    <div class="text-center mb-3">
        <?php // 🖼️ The organisation's own sign-in logo, as on the sign-in page; with none uploaded it prints nothing and the key icon stands in. ?>
        <?php $authLogo = Site::logoImagesFor('signin', (string) (Site::branding('name') ?? $SETTINGS['site']['name'] ?? 'Portal'), ' style="height:' . (Site::hasSigninLogo() === true ? '64' : '48') . 'px;max-width:100%;"', 'mb-2'); ?>
        <?php echo $authLogo; ?>
        <?php if (trim($authLogo) === ''): ?><i class="fa-solid fa-key fa-2x text-muted mb-2" aria-hidden="true"></i><?php endif; ?>
        <h1 class="h4 mb-1"><?php echo htmlspecialchars(t('auth.forgot_password_title'), ENT_QUOTES, 'UTF-8'); ?></h1>
        <p class="text-muted small mb-0"><?php echo htmlspecialchars(t('auth.forgot_intro'), ENT_QUOTES, 'UTF-8'); ?></p>
    </div>

    <?php if ($sent === true): ?>
        <!-- ✅ Generic confirmation (same message regardless of email match) -->
        <div class="alert alert-success small" role="alert">
            <i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>
            <?php echo htmlspecialchars(t('auth.forgot_sent'), ENT_QUOTES, 'UTF-8'); ?>
        </div>
        <a href="<?php echo htmlspecialchars(Site::url('login'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary w-100">
            <i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i> <?php echo htmlspecialchars(t('auth.back_to_login'), ENT_QUOTES, 'UTF-8'); ?>
        </a>
    <?php else: ?>
        <?php if ($problem !== ''): ?>
            <!-- ❌ Why the form came back (#1263 F1) -->
            <div class="alert alert-danger small" role="alert">
                <i class="fa-solid fa-circle-exclamation me-1" aria-hidden="true"></i>
                <?php echo htmlspecialchars($problem, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>
        <!-- 📝 Email form -->
        <form method="post" action="<?php echo htmlspecialchars(Site::url('forgot-password/save'), ENT_QUOTES, 'UTF-8'); ?>" novalidate>
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">

            <div class="mb-3">
                <label for="email" class="form-label"><?php echo htmlspecialchars(t('auth.email_address'), ENT_QUOTES, 'UTF-8'); ?></label>
                <input type="email" class="form-control" id="email" name="email"
                       autocomplete="email" required autofocus
                       placeholder="you@example.com">
            </div>

            <?php echo Captcha::widget(Captcha::FOR_PASSWORD_RESET); ?>

            <button type="submit" class="btn btn-success w-100 mb-3">
                <i class="fa-solid fa-paper-plane me-1" aria-hidden="true"></i> <?php echo htmlspecialchars(t('auth.send_reset_link'), ENT_QUOTES, 'UTF-8'); ?>
            </button>

            <a href="<?php echo htmlspecialchars(Site::url('login'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary w-100">
                <i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i> <?php echo htmlspecialchars(t('auth.back_to_login'), ENT_QUOTES, 'UTF-8'); ?>
            </a>
        </form>
    <?php endif; ?>

</div>

<!-- 📦 JavaScript (CDN with local fallback) -->
<?php echo Asset::bootstrapJs(); ?>

</body>
</html>
