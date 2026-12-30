<?php
// Path: apps/help/getting-started.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Getting Started Guide
 * -----------------------------------------------------------------------------
 * Covers logging in with Microsoft 365 SSO, first-time setup, navigating the
 * portal (dashboard, sidebar, breadcrumbs), and the dark mode toggle.
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @license   All Rights Reserved
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$pageTitle   = 'Help - Getting Started';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Getting Started' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- Getting Started Guide -->
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-rocket me-2"></i>Getting Started</h1>
        <p class="text-secondary mb-0">Everything you need to know to start using the portal.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<!-- Table of contents -->
<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#logging-in" class="badge text-bg-secondary text-decoration-none">Logging In</a>
            <a href="#first-time" class="badge text-bg-secondary text-decoration-none">First-Time Setup</a>
            <a href="#navigating" class="badge text-bg-secondary text-decoration-none">Navigating the Portal</a>
            <a href="#csv-export" class="badge text-bg-secondary text-decoration-none">Exporting Data</a>
            <a href="#personalisation" class="badge text-bg-secondary text-decoration-none">Personalisation (theme + accessibility)</a>
        </div>
    </div>
</div>

<!-- Section 1: Logging In -->
<div class="portal-card p-4 mb-4" id="logging-in">
    <h2 class="h4 mb-3"><i class="fa-solid fa-right-to-bracket me-2 text-primary"></i>Logging In</h2>

    <p>The portal supports two ways to sign in. Most users will use the Microsoft 365 SSO button for a seamless, password-free experience.</p>

    <h5 class="mt-4 mb-3">Option A: Microsoft 365 Single Sign-On (recommended)</h5>

    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div>
                <strong>Open the portal</strong>
                <p class="mb-0 small text-secondary">Navigate to the portal URL in your browser. You will be presented with the sign-in page.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div>
                <strong>Click "Sign in with Microsoft 365"</strong>
                <p class="mb-0 small text-secondary">
                    The blue <span class="badge text-bg-primary"><i class="fa-brands fa-microsoft me-1"></i>Sign in with Microsoft 365</span> button will redirect you to Microsoft's login page.
                </p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div>
                <strong>Authenticate with your organisation account</strong>
                <p class="mb-0 small text-secondary">Enter your organisational email and password (or approve a multi-factor authentication prompt if enabled by your IT team).</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div>
                <strong>You are signed in</strong>
                <p class="mb-0 small text-secondary">You will be redirected back to the portal dashboard automatically. Your avatar will appear in the navigation bar, with your name beside it on a wide screen. You can add your own photo under My account, "Your photo".</p>
            </div>
        </div>
    </div>

    <div class="alert alert-info d-flex gap-2 mb-3" role="alert">
        <i class="fa-solid fa-circle-info mt-1"></i>
        <div>
            <strong>Tip:</strong> If you are already signed in to Microsoft 365 in your browser, you may be logged in automatically without needing to re-enter your credentials.
        </div>
    </div>

    <h5 class="mt-4 mb-3">Option B: Local account login</h5>
    <p>If you have been issued a local username and password (separate from Microsoft 365), you can use the form below the SSO button.</p>

    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-success rounded-pill mt-1">1</span>
            <div>Enter your <strong>username or email</strong> and <strong>password</strong> in the fields provided.</div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-success rounded-pill mt-1">2</span>
            <div>Complete any <strong>CAPTCHA</strong> challenge if one is displayed.</div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-success rounded-pill mt-1">3</span>
            <div>Click the <strong>Login</strong> button.</div>
        </div>
    </div>

    <div class="alert alert-warning d-flex gap-2" role="alert">
        <i class="fa-solid fa-triangle-exclamation mt-1"></i>
        <div>
            <strong>Lockout protection:</strong> After five wrong sign-in tries from one connection, or ten for one account, sign-in is paused for up to 15 minutes. The sign-in page says how long is left. "Forgot password" still works while you wait.
        </div>
    </div>
</div>

<!-- Section 2: First-Time Setup -->
<div class="portal-card p-4 mb-4" id="first-time">
    <h2 class="h4 mb-3"><i class="fa-solid fa-wand-magic-sparkles me-2 text-primary"></i>First-Time Setup</h2>

    <p>There is usually no manual setup required. When you sign in for the first time using Microsoft 365, the portal creates your account using information from your Microsoft profile:</p>
    <?php /* #1042, D-185: whether a first Microsoft or Google sign-in may make an account is a setting (Admin, Integrations). It starts as "allow", so the sentence above stays true unless somebody chooses otherwise, and this note says what a person sees when they have. */ ?>
    <p>Whoever runs your portal or your organisation can switch this off. If they have, the sign-in page says that no account matches your sign-in: ask an administrator to invite you.</p>

    <ul class="list-group list-group-flush mb-3">
        <li class="list-group-item"><i class="fa-solid fa-user me-2 text-primary"></i><strong>Display name</strong> -- pulled from your Microsoft 365 profile</li>
        <li class="list-group-item"><i class="fa-solid fa-envelope me-2 text-primary"></i><strong>Email address</strong> -- your organisational email</li>
        <li class="list-group-item"><i class="fa-solid fa-image me-2 text-primary"></i><strong>Avatar</strong> -- a picture kept by an outside company (your sign-in account's photo, or Gravatar) is shown only where it is allowed, otherwise a plain silhouette. Whoever runs this portal and your organisations decide whether it is allowed and whether it starts on or off; you can switch it off for yourself, or on where it is allowed, under <strong>My account, Outside services</strong></li>
    </ul>

    <div class="alert alert-info d-flex gap-2" role="alert">
        <i class="fa-solid fa-circle-info mt-1"></i>
        <div>
            <strong>Tip:</strong> If your name is incorrect, update your Microsoft 365 profile. The change will be reflected in the portal the next time you sign in.
        </div>
    </div>
</div>

<!-- Section 3: Navigating the Portal -->
<div class="portal-card p-4 mb-4" id="navigating">
    <h2 class="h4 mb-3"><i class="fa-solid fa-compass me-2 text-primary"></i>Navigating the Portal</h2>

    <p>The portal uses a consistent layout with a top navigation bar, breadcrumb trail, and a content area. Here is what each part does:</p>

    <div class="accordion mb-3" id="navAccordion">

        <!-- Dashboard -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#navDashboard" aria-expanded="true">
                    <i class="fa-solid fa-house-chimney me-2"></i>Dashboard
                </button>
            </h2>
            <div id="navDashboard" class="accordion-collapse collapse show" data-bs-parent="#navAccordion">
                <div class="accordion-body">
                    <p class="mb-1">The <strong>Dashboard</strong> is your home page. It displays a grid of application cards for every app that is enabled for your portal (e.g., Expenses). Click any card to open that application.</p>
                    <p class="mb-0 small text-secondary">You can always return to the dashboard by clicking the portal logo or brand name in the top-left corner of the navigation bar.</p>
                </div>
            </div>
        </div>

        <!-- Navigation Bar -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#navNavbar">
                    <i class="fa-solid fa-bars me-2"></i>Navigation Bar
                </button>
            </h2>
            <div id="navNavbar" class="accordion-collapse collapse" data-bs-parent="#navAccordion">
                <div class="accordion-body">
                    <p class="mb-1">The top navigation bar has a <strong>Dashboard</strong> link and an <strong>Apps</strong> menu listing every app you can open. Administrators also have an <strong>Admin</strong> menu, which includes <strong>Settings</strong>. On mobile devices, tap the hamburger menu icon (<i class="fa-solid fa-bars"></i>) to expand the navigation.</p>
                    <p class="mb-0 small text-secondary">The active page is highlighted with bold text so you always know where you are.</p>
                </div>
            </div>
        </div>

        <!-- Breadcrumbs -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#navBreadcrumbs">
                    <i class="fa-solid fa-angles-right me-2"></i>Breadcrumbs
                </button>
            </h2>
            <div id="navBreadcrumbs" class="accordion-collapse collapse" data-bs-parent="#navAccordion">
                <div class="accordion-body">
                    <p class="mb-1">Below the navigation bar, a <strong>breadcrumb trail</strong> shows your current location in the portal hierarchy (e.g., <code>Dashboard &gt; Expense Claims &gt; Claim #12</code>).</p>
                    <p class="mb-0 small text-secondary">Click any earlier breadcrumb to navigate back to that level.</p>
                </div>
            </div>
        </div>

        <!-- User Menu -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#navUserMenu">
                    <i class="fa-solid fa-circle-user me-2"></i>User Menu
                </button>
            </h2>
            <div id="navUserMenu" class="accordion-collapse collapse" data-bs-parent="#navAccordion">
                <div class="accordion-body">
                    <p class="mb-1">In the top-right corner you will see your <strong>avatar</strong>, with your <strong>name</strong> beside it on a wide screen. Click to open a dropdown showing your email, <strong>My Account</strong> and a <strong>Sign Out</strong> option.</p>
                    <p class="mb-0 small text-secondary">On screens narrower than about 1,200 pixels your name is hidden, but your avatar remains visible.</p>
                </div>
            </div>
        </div>

    </div>
</div>

<!-- Section 4: CSV Export -->
<div class="portal-card p-4 mb-4" id="csv-export">
    <h2 class="h4 mb-3"><i class="fa-solid fa-file-csv me-2 text-primary"></i>Exporting Data</h2>

    <p>Many areas of the portal now support <strong>CSV export</strong>, allowing you to download lists and records as spreadsheet-compatible files. Look for the <span class="badge text-bg-success"><i class="fa-solid fa-file-csv me-1"></i>Export CSV</span> button at the top of data lists such as expenses, user management, and logs.</p>

    <div class="alert alert-info d-flex gap-2" role="alert">
        <i class="fa-solid fa-circle-info mt-1"></i>
        <div>
            <strong>Tip:</strong> CSV files can be opened in Microsoft Excel, Google Sheets, or any spreadsheet application for further analysis.
        </div>
    </div>
</div>

<!-- Section 5: Personalisation -->
<div class="portal-card p-4 mb-4" id="personalisation">
    <h2 class="h4 mb-3"><i class="fa-solid fa-palette me-2 text-primary"></i>Personalisation (theme + accessibility)</h2>

    <p>Three small buttons sit near your avatar in the navigation bar — one for theme, one for an accessibility-friendly colour palette, and one for a dyslexia-friendly reading mode. Each remembers your preference per browser.</p>

    <h5 class="mt-4 mb-3">Theme — light / dark / auto</h5>

    <p>Click the <i class="fa-solid fa-circle-half-stroke"></i> button to cycle through three states:</p>

    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1"><i class="fa-solid fa-sun"></i></span>
            <div>
                <strong>Light</strong>
                <p class="mb-0 small text-secondary">Light surfaces, dark text. The portal's default visual.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1"><i class="fa-solid fa-moon"></i></span>
            <div>
                <strong>Dark</strong>
                <p class="mb-0 small text-secondary">Dark surfaces, light text. Easier on the eyes in low light.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1"><i class="fa-solid fa-circle-half-stroke"></i></span>
            <div>
                <strong>Auto</strong>
                <p class="mb-0 small text-secondary">Follows your operating system's theme preference. If your OS switches to dark mode in the evening (e.g. macOS / Windows scheduled), the portal switches with it without a refresh.</p>
            </div>
        </div>
    </div>

    <h5 class="mt-4 mb-3">Colour-blind safe palette</h5>

    <p>The <i class="fa-solid fa-eye-low-vision"></i> button toggles an accessibility-friendly colour palette designed for the most common forms of colour-blindness (deuteranopia + protanopia, affecting roughly 5% of men globally).</p>

    <p>When enabled, the portal swaps its status colours for combinations that don't rely on red/green contrast:</p>

    <div class="list-group list-group-flush mb-3 small">
        <div class="list-group-item">
            <strong>Success / approved</strong>
            <span class="text-secondary"> — bluish-green instead of pure green</span>
        </div>
        <div class="list-group-item">
            <strong>Danger / rejected</strong>
            <span class="text-secondary"> — vermillion (orange-red) instead of pure red</span>
        </div>
        <div class="list-group-item">
            <strong>Warning / pending</strong>
            <span class="text-secondary"> — bright orange (high contrast, distinguishable)</span>
        </div>
        <div class="list-group-item">
            <strong>Info / accent</strong>
            <span class="text-secondary"> — sky blue (always distinguishable)</span>
        </div>
    </div>

    <p class="small text-secondary mb-3">The button shows as tinted when the palette is active. Your site's brand colour is unaffected — only status colours change.</p>

    <h5 class="mt-4 mb-3">Dyslexia-friendly reading mode</h5>

    <p>The <i class="fa-solid fa-book-open-reader"></i> button turns on a reading mode designed to make text easier to follow for readers with dyslexia. It follows the British Dyslexia Association's style guidance:</p>

    <div class="list-group list-group-flush mb-3 small">
        <div class="list-group-item">
            <strong>Clear sans-serif type</strong>
            <span class="text-secondary"> — switches to a plain, evenly-weighted font (no web download; uses fonts already on your device)</span>
        </div>
        <div class="list-group-item">
            <strong>More breathing room</strong>
            <span class="text-secondary"> — wider spacing between letters and words, and taller line spacing</span>
        </div>
        <div class="list-group-item">
            <strong>Left-aligned text</strong>
            <span class="text-secondary"> — avoids the uneven gaps of justified paragraphs</span>
        </div>
    </div>

    <p class="small text-secondary mb-3">The button shows as tinted when reading mode is active. It works alongside the theme and colour-blind settings — you can combine all three.</p>

    <div class="alert alert-info d-flex gap-2" role="alert">
        <i class="fa-solid fa-circle-info mt-1"></i>
        <div>
            <strong>Note:</strong> These preferences are stored per-browser. If you use multiple browsers or devices, you'll need to set them on each one separately.
        </div>
    </div>
</div>

<!-- Navigation -->
<div class="d-flex justify-content-between">
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">
        <i class="fa-solid fa-arrow-left me-1"></i>Help Centre
    </a>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/expenses'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary">
        Expenses Guide<i class="fa-solid fa-arrow-right ms-1"></i>
    </a>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
