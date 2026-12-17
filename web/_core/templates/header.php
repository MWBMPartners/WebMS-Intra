<?php
// Path: _core/templates/header.php
/**
 * -----------------------------------------------------------------------------
 * Shared Page Header Template 📄
 * -----------------------------------------------------------------------------
 * Outputs the DOCTYPE, <head> section, opening <body>, navbar, and opens the
 * main content container. Each app page sets a few variables before including
 * this template:
 *
 *   $pageTitle   = 'Submit Expense Claim';   // Browser tab title
 *   $pageSection = 'expenses';               // Nav highlighting key
 *   $breadcrumbs = ['Expenses' => '/expenses', 'Submit' => ''];  // Optional
 *
 * @package   Portal\Core\Templates
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.1
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Asset;
use Portal\Core\Auth;
use Portal\Core\I18n;
use Portal\Core\Logger;
use Portal\Core\Maintenance;
use Portal\Core\Router;
use Portal\Core\Site;

// 🛡️ Ensure session is started (needed for CSRF meta tag and nav user info)
Auth::ensureSession();

// 📌 Defaults for page variables (app files override these before include)
$pageTitle   = $pageTitle   ?? 'Portal';
$pageSection = $pageSection ?? '';
$breadcrumbs = $breadcrumbs ?? [];

// 🛡️ #508 — a breadcrumb trail is [label => address, …]. Two pages once
// passed a list of small arrays instead
// ([['label' => …, 'url' => …], …]): the loop further down this file then
// handed an ARRAY to htmlspecialchars(), which only accepts a string, so
// the page died half drawn and ten error rows were written for the one
// mistake. Now a wrong-shaped trail is simply dropped — the page draws
// without a trail instead of crashing — and exactly ONE clear row names
// the address, so the mistake is easy to find instead of buried under
// nine repeats of it.
//
// Checked by VALUE TYPE, not array_is_list(): a label that happens to be
// all digits (for example the year '2026') becomes an integer array key in
// PHP, which is still a perfectly valid trail — array_is_list() would
// wrongly reject it, because a map with an accidental sequential-integer
// key layout looks like a list to that function.
//
// WHAT THIS CANNOT DO: fix the trail. The page that built it still has to
// be corrected — this guard only stops the crash and points at the cause.
foreach ($breadcrumbs as $crumbUrl) {
    if (is_string($crumbUrl) === false) {
        Logger::errorPlatform(
            'PHP',
            'Error',
            'BREADCRUMB_SHAPE',
            'Breadcrumb trail is the wrong shape',
            'Address: /' . Router::extractPath() . ' — expected [label => address, …]; a value was not text'
        );
        $breadcrumbs = [];
        break;
    }
}

// 🧭 The front address of the organisation this page belongs to: "/" on an
// ordinary installation, "/north/" where organisations are told apart by the
// first part of the address (#536). It is printed further down, ONCE, as
// <meta name="portal-base">, for the portal's script FILES: a file under
// /assets/js/ is the same for every organisation and has no PHP in it, so
// it cannot ask Site::url(). `Portal.url()` in portal.js reads the tag
// instead. A script written inside a PHP page does not need the tag: it
// prints Router::urlForScript() directly.
//
// The tag is left out altogether when no organisation's part is in use (the
// address is then plain "/"). That keeps every page of an ordinary
// installation byte for byte as it was before the tag existed, which is how
// the link sweep is shown to have changed nothing there; Portal.url() takes
// a missing tag to mean "/".
//
// WHAT IT CANNOT DO: reach a page that prints its own <head> without this
// file. Such a page must print the same tag if it loads a script file that
// calls Portal.url().
$portalBaseAddress = Site::url('');

// 🌐 Site branding — use Site::branding() for multi-site, fallback to settings.
// $siteColor is injected as --portal-primary on the <html> element below so
// portal.css's design tokens shift to the site's brand colour automatically.
$siteName    = Site::branding('name') ?? App::settings('site.name') ?? 'Portal';
$siteColor   = Site::branding('color') ?? '#5e6ad2';
// 🏷️ Brand-aware favicon (Claude Design brand kit). Resolution chain:
//   1. Tenant override (Site::branding('favicon'))
//   2. Active brand's icon.svg (resolved from brand-defaults.php assetFolder)
//   3. Top-level fallback at /assets/images/icon.svg.
$activeAssetFolder = (function (): string {
    $industry = (string) (App::settings('portal.industry') ?? '');
    $presets  = (array) (require PORTAL_CORE . DIRECTORY_SEPARATOR . 'brand-defaults.php');
    $preset   = $presets[$industry] ?? $presets[''] ?? [];
    return (string) ($preset['assetFolder'] ?? 'webms-intra');
})();
$brandIconPath = '/assets/images/brandkit/assets/' . $activeAssetFolder . '/icon.svg'; // address-check: allow — the end of a file name under /assets/, which the web server answers itself; not a page
$siteFavicon   = Site::branding('favicon') ?? $brandIconPath;

// 🏷️ "Powered by <product>" attribution — same rule as the footer span.
// Custom-branded sites get a <meta name="generator"> tag so site analysers
// (Wappalyzer, browser dev tools, etc.) can attribute the platform.
// Admins opt out via the `branding.hidePoweredBy` setting.
// The product name (WebMS Intra / ChurchMS / etc.) comes from the brand
// layer — see issue #296 and Site::productName().
$showPoweredByMeta = (App::settings('branding.hidePoweredBy') !== 'true')
    && (Site::usesCustomBranding() === true);
$productName = Site::productName();

// 🤖 Robots / AI-crawler policy.
// Internal-facing portal by default — meta-robots emits noindex,nofollow
// for both general search engines AND AI training crawlers unless the
// site has explicitly opted in. The settings are:
//   site.allowIndexing    = 'true' to allow general search engines
//   site.allowAiIndexing  = 'true' to allow AI/LLM training crawlers
// Both default to 'false'. robots.txt at /robots.txt is the belt-and-braces
// version for bots that don't read HTML meta tags.
$allowIndexing   = (App::settings('site.allowIndexing')   ?? 'false') === 'true';
$allowAiIndexing = (App::settings('site.allowAiIndexing') ?? 'false') === 'true';
$robotsContent   = $allowIndexing === true ? 'index, follow' : 'noindex, nofollow';
$aiRobotsContent = $allowAiIndexing === true ? 'index, follow' : 'noai, noimageai';

// 🎨 Derive --portal-primary-rgb (comma-separated R,G,B) from the hex colour
// so portal.css's rgba()-based focus rings and shadows tint correctly.
// Accepts #RGB / #RRGGBB; falls back to the indigo default on bad input.
$hex = ltrim((string) $siteColor, '#');
if (strlen($hex) === 3) {
    $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
}
if (preg_match('/^[0-9a-fA-F]{6}$/', $hex) === 1) {
    $siteColorRgb = (int) hexdec(substr($hex, 0, 2)) . ', '
                  . (int) hexdec(substr($hex, 2, 2)) . ', '
                  . (int) hexdec(substr($hex, 4, 2));
} else {
    $siteColor    = '#5e6ad2';
    $siteColorRgb = '94, 106, 210';
}

// 🔒 Security headers
header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
// (#1095) No Referrer-Policy is sent here. `bootstrap.php` already sends one
// from the `portal.headers.referrer_policy` setting, and a second header() call
// of the same name REPLACES the first, so a fixed value written here made that
// setting do nothing on every page drawn through this template.
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('Strict-Transport-Security: max-age=63072000; includeSubDomains; preload');
// 🔐 Content Security Policy (#144 — nonce-based tightening).
//    Per-request nonce on script-src so modern browsers strictly enforce
//    the nonce against inline <script> tags (XSS-injected ones lacking
//    the matching nonce are refused). 'unsafe-inline' kept as a
//    fallback for browsers that don't understand nonces — CSP3 specifies
//    that nonce overrides 'unsafe-inline' on supporting browsers, so
//    this is purely additive defence-in-depth.
//
//    style-src retains 'unsafe-inline' for now — style nonce-ing is a
//    larger refactor scoped as a follow-up to #144.
$csp_nonce = \Portal\Core\App::cspNonce();
// 🔐 Page-scoped CSP extensions — a controller may set
//    $cspImgExtra / $cspMediaExtra / $cspFrameExtra (space-separated
//    source lists) BEFORE requiring header.php to widen those directives
//    for that page only.
//
//    HARDENING: the extension string is interpolated verbatim into the CSP
//    header, so we REFUSE any value containing characters that could smuggle
//    additional directives (';', CR/LF) or break out of the token stream
//    (single/double quote). trim() alone would be insufficient — a future
//    caller passing tainted data (settings value, query param, per-site
//    config) could otherwise add 'sandbox', 'worker-src *', 'report-uri
//    https://attacker.tld/x', etc. Silent-drop keeps the base policy intact.
//
//    OPT-IN: media-src is only emitted when a page sets $cspMediaExtra, so
//    pages that don't opt in continue to fall through to default-src 'self'
//    exactly as before — behaviour-neutral for every existing page.
$cspExtSanitise = static function ($raw): string {
    if (isset($raw) === false) {
        return '';
    }
    $s = trim((string) $raw);
    if ($s === '') {
        return '';
    }
    if (preg_match('/[;\r\n\'"]/', $s) === 1) {
        return '';
    }
    return ' ' . $s;
};
//    ADDITION (#386 Phase 1.5): $cspConnectExtra follows the IDENTICAL
//    pattern — the Event Team Hub's direct-to-Cloudflare upload widget
//    needs the browser to XHR straight to Cloudflare's upload host, which
//    the hard-coded `connect-src 'self'` below never allowed for. Unset
//    (every existing page) ⇒ empty string ⇒ byte-identical header.
$cspImgExtra     = $cspExtSanitise($cspImgExtra     ?? null);
// 🛂 #778 — the picture hosts of the OUTSIDE SERVICES the person signed in is
//    allowed to use (their Gravatar picture, their sign-in provider's photo),
//    and nothing else. `OutsideServices::cspImgSources()` is the ONLY place a
//    member-identifying host reaches this rule: no page may name one in
//    `$cspImgExtra` (`tools/audit-checks/check_outside_services_gated.py`
//    fails if one does). With every service off — the default — it answers ''
//    and the header is byte-identical to what it was before #778.
//
//    This is the SECOND defence. The first is that the address is never built
//    at all unless the service is allowed (Avatar asks the same class), so a
//    refused picture is a silhouette, not a broken image the browser refused.
//
//    WRAPPED, because this runs on every page and files reach a shared host one
//    at a time: if the class is not there yet, the page must still draw, with
//    no outside host allowed — the safe direction.
try {
    $cspImgExtra .= $cspExtSanitise(\Portal\Core\OutsideServices::cspImgSources());
} catch (\Throwable $outsideServicesError) {
    error_log('[WebMS-Intra] header.php: the outside-services picture hosts could not be worked out, so none are allowed: '
        . $outsideServicesError->getMessage());
}
$cspMediaExtra   = $cspExtSanitise($cspMediaExtra   ?? null);
$cspFrameExtra   = $cspExtSanitise($cspFrameExtra   ?? null);
$cspConnectExtra = $cspExtSanitise($cspConnectExtra ?? null);
// 📎 $cspScriptExtra follows the same opt-in pattern: only the page that opens Google's file
//    picker (documents/link/google) sets it, to Google's own script hosts. Unset (every other
//    page) it is '' and the header is byte-identical to before.
$cspScriptExtra  = $cspExtSanitise($cspScriptExtra  ?? null);
// 🤖 #1092 — the robot check's own hosts, for the provider in use and no other.
//    `Captcha::cspSources()` is the ONE place they are written. They are added
//    on EVERY page, not by a per-page flag: a widget on a page nobody flagged
//    was refused by this rule (reCAPTCHA and hCaptcha on five forms), and
//    allowing a host causes no request by itself. WRAPPED like the picture
//    hosts above: if the class is not there yet, nothing is added (the safe
//    direction) and the page still draws.
$cspCaptchaScript = '';
$cspCaptchaStyle  = '';
try {
    $captchaSources    = \Portal\Core\Captcha::cspSources();
    $cspCaptchaScript  = $cspExtSanitise($captchaSources['script']);
    $cspCaptchaStyle   = $cspExtSanitise($captchaSources['style']);
    $cspFrameExtra    .= $cspExtSanitise($captchaSources['frame']);
    $cspConnectExtra  .= $cspExtSanitise($captchaSources['connect']);
} catch (\Throwable $captchaSourcesError) {
    error_log('[WebMS-Intra] header.php: the robot check\'s page-rule hosts could not be worked out, so none are allowed: '
        . $captchaSourcesError->getMessage());
}
$mediaSrcDirective = $cspMediaExtra !== '' ? "media-src 'self'{$cspMediaExtra}; " : '';
header("Content-Security-Policy: default-src 'self'; "
    . "script-src 'self' 'nonce-{$csp_nonce}' 'unsafe-inline' https://cdn.jsdelivr.net https://challenges.cloudflare.com{$cspCaptchaScript}{$cspScriptExtra}; "
    . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com{$cspCaptchaStyle}; "
    . "font-src 'self' https://cdnjs.cloudflare.com; "
    . "img-src 'self' data:{$cspImgExtra}; "
    . "connect-src 'self'{$cspConnectExtra}; "
    . $mediaSrcDirective
    . "frame-src https://challenges.cloudflare.com{$cspFrameExtra}; "
    . "base-uri 'self'; "
    . "form-action 'self'");

// 🎨 Determine initial theme from localStorage (handled by JS, default light)
?>
<!doctype html>
<html lang="<?php echo htmlspecialchars(I18n::locale(), ENT_QUOTES, 'UTF-8'); ?>"
      dir="<?php echo I18n::dir(); ?>"
      data-bs-theme="light"
      style="--portal-primary: <?php echo htmlspecialchars($siteColor, ENT_QUOTES, 'UTF-8'); ?>; --portal-primary-rgb: <?php echo htmlspecialchars($siteColorRgb, ENT_QUOTES, 'UTF-8'); ?>;">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <?php
    // 🔐 The key that locks a browser-side draft (#1263 M27, D-273). EMPTY (the
    //    tag is still printed) for a visitor or a kiosk browser: the script reads
    //    "present but empty" as "nobody may keep a draft here" and erases every
    //    draft it finds. The key is never the session id (FormKeep::draftKey()).
    ?>
    <meta name="portal-draft-key" content="<?php echo htmlspecialchars(\Portal\Core\FormKeep::draftKeyNow(), ENT_QUOTES, 'UTF-8'); ?>">
<?php if (Site::pathPrefix() !== ''): ?>
    <meta name="portal-base" content="<?php echo htmlspecialchars($portalBaseAddress, ENT_QUOTES, 'UTF-8'); ?>">
<?php endif; ?>
    <meta name="theme-color" content="<?php echo htmlspecialchars($siteColor, ENT_QUOTES, 'UTF-8'); ?>">

    <?php
    // 🔗 #569 — the description, canonical address and preview card. One
    //    shared file, because the pages that print their own <head> (the
    //    sign-in page and the public forms among them) need exactly the
    //    same tags and must not each hold a copy. head-meta.php's own
    //    header says why no count of those pages is given.
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'head-meta.php';
    ?>
    <!-- 🤖 Robots / AI-crawler policy (defaults to deny; admin opt-in) -->
    <meta name="robots"    content="<?php echo htmlspecialchars($robotsContent,   ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="googlebot" content="<?php echo htmlspecialchars($robotsContent,   ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="bingbot"   content="<?php echo htmlspecialchars($robotsContent,   ENT_QUOTES, 'UTF-8'); ?>">
    <!-- AI crawlers: separate opt-in so a site can be indexable by search engines
         while still blocking LLM training crawlers. -->
    <meta name="ai-robots"     content="<?php echo htmlspecialchars($aiRobotsContent, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="GPTBot"        content="<?php echo htmlspecialchars($aiRobotsContent, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="ChatGPT-User"  content="<?php echo htmlspecialchars($aiRobotsContent, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="anthropic-ai"  content="<?php echo htmlspecialchars($aiRobotsContent, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="ClaudeBot"     content="<?php echo htmlspecialchars($aiRobotsContent, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="Google-Extended" content="<?php echo htmlspecialchars($aiRobotsContent, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="PerplexityBot" content="<?php echo htmlspecialchars($aiRobotsContent, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="CCBot"         content="<?php echo htmlspecialchars($aiRobotsContent, ENT_QUOTES, 'UTF-8'); ?>">

    <?php if ($showPoweredByMeta === true): ?>
    <meta name="generator" content="<?php echo htmlspecialchars($productName, ENT_QUOTES, 'UTF-8'); ?>">
    <?php endif; ?>
    <!-- 📱 PWA / iOS home-screen polish (#141). apple-mobile-web-app-title
         is brand-aware ($productName, resolved above) — it's the caption
         iOS shows under the home-screen icon once "Add to Home Screen" is
         used, so it must never read "WebMS Intra" on a ChurchMS install.
         mobile-web-app-capable is the non-prefixed standard-track twin of
         the apple- one, recommended alongside it on modern Chromium too. -->
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="<?php echo htmlspecialchars($productName, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="manifest" href="<?php echo '/manifest.json'; // address-check: allow — one description of the installable app for the whole installation: manifest.php starts the app at the top address, and sw.js and the sign-out page keep it under this exact name (#536) ?>">
    <?php /* 🔖 The three icon links used to be written HERE. They moved into
             head-meta.php on 30 October 2026 (#680), which this file requires
             about thirty lines above, so there is still exactly one copy —
             and every page that draws its OWN <head> now gets them too.
             `$siteFavicon` and `$brandIconPath` are still worked out at the
             top of this file; head-meta.php takes them with `??=` rather than
             working them out again. */ ?>
    <title><?php echo htmlspecialchars($pageTitle . ' - ' . $siteName, ENT_QUOTES, 'UTF-8'); ?></title>

    <!-- 🎨 Stylesheets (CDN with local fallback, RTL variant if needed) -->
    <?php echo Asset::brandFontsCss(); ?>
    <?php echo Asset::bootstrapCss(I18n::isRtl()); ?>

    <?php echo Asset::fontAwesomeCss(); ?>

    <?php echo Asset::portalCss(); ?>
    <?php
    // 🎨 D-091 (#852 item 3): readable colours worked out from the organisation's
    //    own colour, for both themes — the words on it, its hover and pressed
    //    shades, its faint-panel shade, and the colour used as words. Printed
    //    AFTER portal.css and with heavier selectors, so these win. See
    //    Portal\Core\BrandColour for why each is what it is.
    echo \Portal\Core\BrandColour::styleBlock((string) $siteColor);
    ?>

    <!-- 🌙 Prevent FOUC: apply saved theme + accessibility prefs before paint -->
    <script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
    (function(){
        var html = document.documentElement;
        // 🧩 The top bar's "menus work" mark (`data-portal-menus`) is NOT set
        // here (#822 round 2). It used to be, and this script running proves
        // only that inline scripts run — not that Bootstrap's dropdown code
        // arrived. With Bootstrap blocked (the CDN copy AND the local copy
        // failing) the mark switched the hover/focus fallback off while no
        // button could open its menu, so no app, no Admin page and no Sign
        // out could be reached from the bar (measured in Edge). portal.js
        // sets it once `bootstrap.Dropdown` exists.
        // Theme: 'light' / 'dark' / 'auto' (or null/missing = 'auto' default).
        var t = localStorage.getItem('portal-theme');
        if (t === 'auto' || t === null) {
            var prefersDark = window.matchMedia
                && window.matchMedia('(prefers-color-scheme: dark)').matches;
            html.setAttribute('data-bs-theme', prefersDark ? 'dark' : 'light');
        } else if (t === 'dark' || t === 'light') {
            html.setAttribute('data-bs-theme', t);
        }
        // Colour-blind safe palette (toggleable, opt-in)
        if (localStorage.getItem('portal-cb') === 'on') {
            html.setAttribute('data-portal-cb', 'on');
        }
        // Dyslexia-friendly reading mode (toggleable, opt-in)
        if (localStorage.getItem('portal-read') === 'on') {
            html.setAttribute('data-portal-read', 'on');
        }
    })();
    </script>

    <!-- 🖨️ Print stylesheet (#241). Activated by @media print + .print-view body class. -->
    <link rel="stylesheet" href="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/css/print.css'), ENT_QUOTES, 'UTF-8'); ?>" media="print">
<?php
// The second link below is switched off (`disabled`), so a browser never
// fetches it. It carried onload="this.media='not all'" until #625. That
// handler was removed because browsers refuse every handler written on an
// element of a page with this header (#144), and the new check for that fails
// on one. Removing it changes nothing a person can see: a stylesheet that is
// never fetched never finishes loading, so the handler had never run. The
// link itself is left exactly as it was. This note is a PHP comment so that
// it is not sent to every browser.
?>
    <link rel="stylesheet" href="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/css/print.css'), ENT_QUOTES, 'UTF-8'); ?>" media="screen" disabled>
</head>
<body data-portal-name="<?php echo htmlspecialchars((string) ($SETTINGS['site']['name'] ?? 'Portal'), ENT_QUOTES, 'UTF-8'); ?>" data-print-date="<?php echo htmlspecialchars(date('Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>" data-portal-authenticated="<?php echo \Portal\Core\Auth::check() === true ? '1' : '0'; ?>">

<!-- ⚠️ Global noscript banner — visible only when JS is disabled -->
<noscript>
    <div class="portal-noscript-banner" role="alert"
         style="background:#fff3cd;color:#664d03;border-bottom:2px solid #ffc107;padding:.75rem 1rem;text-align:center;font-size:.9rem;">
        <strong>JavaScript is disabled.</strong>
        Core features (navigation, forms, login) will still work, but some interactive
        features (passkeys, dynamic form rows, dark mode) require JavaScript.
    </div>
    <style>
        /* 📌 No-JS global overrides */
        .accordion-collapse { display: block !important; }
        .navbar .dropdown:hover > .dropdown-menu,
        .navbar .dropdown:focus-within > .dropdown-menu { display: block; margin-top: 0; }
        .collapse:not(.navbar-collapse) { display: block !important; }
    </style>
</noscript>

<!-- ♿ Skip to main content link (WCAG 2.4.1) -->
<a href="#main-content" class="portal-skip-link"><?php echo htmlspecialchars(t('nav.skip_to_content'), ENT_QUOTES, 'UTF-8'); ?></a>

<?php
// 🧭 Include the navigation bar
require __DIR__ . DIRECTORY_SEPARATOR . 'nav.php';
?>

<main class="portal-main" id="main-content" role="main">
<div class="container">

<?php
// 💬 The message the last form left for this page, once. See flash.php.
require __DIR__ . DIRECTORY_SEPARATOR . 'flash.php';
?>

<?php
// 🚧 #509 point 3 — the maintenance-bypass banner. A GLOBAL administrator
// (see Maintenance::currentUserCanBypass()'s own doc comment — narrowed
// from "any administrator" to global-only by an owner decision on
// 20 September 2026, #515) can carry on using the portal untouched while
// maintenance mode holds everybody else back, with nothing anywhere telling
// them that is what is happening. Drawn only for exactly that visitor, so
// it costs nothing for anyone else and nothing at all when maintenance is
// off. Plain text, not a t() key on purpose — this is a one-off operational
// notice for an administrator mid-upgrade, not user-facing product copy
// that needs translating.
if (Maintenance::isActive() === true && Maintenance::currentUserCanBypass() === true): ?>
    <div class="alert alert-warning small mb-3" role="status">
        <i class="fa-solid fa-triangle-exclamation me-1"></i>
        Maintenance mode is on. Everyone who is not a global administrator sees a holding page until it is finished.
    </div>
<?php endif; ?>

<?php
// 🍞 Render breadcrumbs if provided
if (count($breadcrumbs) > 0) {
    echo '<nav aria-label="breadcrumb" class="portal-breadcrumb">';
    echo '<ol class="breadcrumb">';
    $i = 0;
    $total = count($breadcrumbs);
    foreach ($breadcrumbs as $label => $url) {
        $i++;
        // 🛡️ PHP casts a purely-numeric array key (e.g. a DB-sourced
        //     fullName of '12345') to int. Under strict_types that makes
        //     htmlspecialchars() throw a TypeError, fatalling the page —
        //     cast back to string defensively before escaping.
        $label = (string) $label;
        // ♿ ONLY THE LAST ENTRY IS THE CURRENT PAGE (#612). This used to read
        //    `$i === $total || $url === ''`, so every entry with no address was
        //    marked as the current page too. A page whose trail has an entry
        //    with no address in the middle ("Maintenance", which has no page of
        //    its own) then had TWO entries marked current, and a screen reader
        //    announced "current page" twice. An earlier entry with no address
        //    is now plain words: no link, no "current page", and not drawn in
        //    the current page's bold style either. WHAT THIS CANNOT DO: a trail
        //    whose LAST entry has an address still marks that last entry current
        //    (the page is the last step of its own trail), as it always did.
        if ($i === $total) {
            // Active (current) breadcrumb
            echo '<li class="breadcrumb-item active" aria-current="page">';
            echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
            echo '</li>';
        } elseif ($url === '') {
            // An earlier entry that has no page of its own: words only.
            echo '<li class="breadcrumb-item">';
            echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
            echo '</li>';
        } else {
            echo '<li class="breadcrumb-item">';
            echo '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">';
            echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
            echo '</a></li>';
        }
    }
    echo '</ol>';
    echo '</nav>';
}

// 🛟 "Help for this page": on an admin address, for administrators, one link to
//    the guide that covers it (\Portal\Core\AdminHelp is the one list). Words
//    only, no script. It names a whole guide and never a heading inside one.
if (defined('PORTAL_CURRENT_ROUTE') === true && \Portal\Core\App::isAdmin() === true) {
    $adminGuide = \Portal\Core\AdminHelp::guideFor((string) PORTAL_CURRENT_ROUTE);
    if ($adminGuide !== null) {
        echo '<p class="small text-end mb-2 portal-admin-help"><a href="'
            . htmlspecialchars(\Portal\Core\Site::url($adminGuide), ENT_QUOTES, 'UTF-8')
            . '"><i class="fa-solid fa-circle-question me-1" aria-hidden="true"></i>Help for this page</a></p>';
    }
}
?>
