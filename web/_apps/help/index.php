<?php
// Path: apps/help/index.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Home Page
 * -----------------------------------------------------------------------------
 * Overview page with cards linking to each help section. Provides a quick-links
 * area and a responsive grid of clickable topic cards with icons.
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @license   All Rights Reserved
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

// Page metadata for the template system
$pageTitle   = 'Help Centre';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- Help Centre Home -->
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-circle-question me-2"></i>Help Centre</h1>
        <p class="text-secondary mb-0">Find guides, tips, and answers for every part of the portal.</p>
    </div>
</div>

<!-- Quick Links -->
<div class="alert alert-primary d-flex align-items-start gap-3 mb-4" role="alert">
    <i class="fa-solid fa-bolt fa-lg mt-1"></i>
    <div>
        <h6 class="alert-heading mb-1">Quick Links</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/getting-started'), ENT_QUOTES, 'UTF-8'); ?>" class="badge text-bg-primary text-decoration-none">
                <i class="fa-solid fa-rocket me-1"></i>Getting Started
            </a>
            <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/expenses'), ENT_QUOTES, 'UTF-8'); ?>" class="badge text-bg-primary text-decoration-none">
                <i class="fa-solid fa-receipt me-1"></i>Submit an Expense
            </a>
            <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/approvals'), ENT_QUOTES, 'UTF-8'); ?>" class="badge text-bg-primary text-decoration-none">
                <i class="fa-solid fa-check-double me-1"></i>Approve a Claim
            </a>
            <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>" class="badge text-bg-primary text-decoration-none">
                <i class="fa-solid fa-comments me-1"></i>FAQ
            </a>
        </div>
    </div>
</div>

<!-- Help Topic Cards Grid -->
<div class="row g-4">

    <!-- Getting Started -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/getting-started'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-primary bg-opacity-10 text-primary" style="width:48px;height:48px;">
                        <i class="fa-solid fa-rocket fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Getting Started</h5>
                </div>
                <p class="text-secondary mb-0 small">Logging in, navigating the portal, first-time setup, and personalising your experience.</p>
            </div>
        </a>
    </div>

    <!-- Expenses -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/expenses'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-success bg-opacity-10 text-success" style="width:48px;height:48px;">
                        <i class="fa-solid fa-receipt fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Expenses</h5>
                </div>
                <p class="text-secondary mb-0 small">Submitting expense claims, uploading receipts, tracking statuses, and understanding the workflow.</p>
            </div>
        </a>
    </div>

    <!-- Approvals -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/approvals'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-warning bg-opacity-10 text-warning" style="width:48px;height:48px;">
                        <i class="fa-solid fa-check-double fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Approvals</h5>
                </div>
                <p class="text-secondary mb-0 small">For approvers: reviewing claims, making decisions, and leaving comments.</p>
            </div>
        </a>
    </div>

    <!-- Treasury -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/treasury'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-info bg-opacity-10 text-info" style="width:48px;height:48px;">
                        <i class="fa-solid fa-money-bill-wave fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Treasury</h5>
                </div>
                <p class="text-secondary mb-0 small">For treasury staff: recording reimbursements, payment references, and generating PDFs.</p>
            </div>
        </a>
    </div>

    <!-- Admin -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-danger bg-opacity-10 text-danger" style="width:48px;height:48px;">
                        <i class="fa-solid fa-gear fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Admin Guide</h5>
                </div>
                <p class="text-secondary mb-0 small">For administrators: managing settings, user roles, Gatekeeper access, and viewing logs.</p>
            </div>
        </a>
    </div>

    <!-- Calendar -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/calendar'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-primary bg-opacity-10 text-primary" style="width:48px;height:48px;">
                        <i class="fa-solid fa-calendar-days fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Calendar</h5>
                </div>
                <p class="text-secondary mb-0 small">Seven view modes (day / week / month / year planner / list), date navigation, filters, and admin tools for categories and month themes.</p>
            </div>
        </a>
    </div>

    <!-- Prayer Requests -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/prayer-requests'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-success bg-opacity-10 text-success" style="width:48px;height:48px;">
                        <i class="fa-solid fa-hands-praying fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Prayer Requests</h5>
                </div>
                <p class="text-secondary mb-0 small">Submitting prayer requests, choosing visibility, anonymous submissions, and the moderation lifecycle.</p>
            </div>
        </a>
    </div>

    <!-- Noticeboard -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/noticeboard'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-info bg-opacity-10 text-info" style="width:48px;height:48px;">
                        <i class="fa-solid fa-thumbtack fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Noticeboard</h5>
                </div>
                <p class="text-secondary mb-0 small">The visual poster wall — Canva, image, video and text posters, weekday scheduling, styling, and QR sharing.</p>
            </div>
        </a>
    </div>

    <!-- Linking files from Microsoft and Google -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/linked-files'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-primary bg-opacity-10 text-primary" style="width:48px;height:48px;">
                        <i class="fa-solid fa-link fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Linking files</h5>
                </div>
                <p class="text-secondary mb-0 small">Adding a file from OneDrive, SharePoint or Google Drive to Documents as a link, and what the warning about sharing means.</p>
            </div>
        </a>
    </div>

    <!-- Asset Tracker -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/assets'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-success bg-opacity-10 text-success" style="width:48px;height:48px;">
                        <i class="fa-solid fa-boxes-stacked fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Asset Tracker</h5>
                </div>
                <p class="text-secondary mb-0 small">Adding assets, ownership, lending and borrowing, maintenance logs, licences, printed labels, and the public lost-and-found page.</p>
            </div>
        </a>
    </div>

    <!-- Small Groups -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/small-groups'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-info bg-opacity-10 text-info" style="width:48px;height:48px;">
                        <i class="fa-solid fa-people-group fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Small Groups</h5>
                </div>
                <p class="text-secondary mb-0 small">Groups and classes, member roles, join requests, meeting rolls, and the optional Attendance headcount link.</p>
            </div>
        </a>
    </div>

    <!-- Outside Calendars (#514 part 8). Its link comes from Site::url(), so it
         keeps the organisation's own address prefix. -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/calendar-imports'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-primary bg-opacity-10 text-primary" style="width:48px;height:48px;">
                        <i class="fa-solid fa-rss fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Outside Calendars</h5>
                </div>
                <p class="text-secondary mb-0 small">Copying events in from a published calendar, who sees them, choices, rules, approval, and API keys.</p>
            </div>
        </a>
    </div>

    <!-- Translations & Languages -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/translations'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-primary bg-opacity-10 text-primary" style="width:48px;height:48px;">
                        <i class="fa-solid fa-globe fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Translations</h5>
                </div>
                <p class="text-secondary mb-0 small">Changing your language, contributing translations, and managing multilingual support.</p>
            </div>
        </a>
    </div>

    <!-- FAQ -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-secondary bg-opacity-10 text-secondary" style="width:48px;height:48px;">
                        <i class="fa-solid fa-comments fa-lg"></i>
                    </span>
                    <h5 class="mb-0">FAQ</h5>
                </div>
                <p class="text-secondary mb-0 small">Frequently asked questions covering login issues, expenses, permissions, and more.</p>
            </div>
        </a>
    </div>

    <!-- ⚠️ These six guides already existed and already had working addresses,
         but nothing on this page linked to them, so nobody could find them
         unless they knew the address by heart. Added 2026-09-07. -->

    <!-- Venue Bookings -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/venues'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-primary bg-opacity-10 text-primary" style="width:48px;height:48px;">
                        <i class="fa-solid fa-building-columns fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Venue Bookings</h5>
                </div>
                <p class="text-secondary mb-0 small">Recording bookings of a building you hire, hire agreements, invoices, and the "is it booked?" warnings on the calendar.</p>
            </div>
        </a>
    </div>

    <!-- Forms Builder -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/forms'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-success bg-opacity-10 text-success" style="width:48px;height:48px;">
                        <i class="fa-solid fa-clipboard-list fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Forms Builder</h5>
                </div>
                <p class="text-secondary mb-0 small">Building your own forms, publishing them inside the portal or as a public link, and reviewing the answers people send.</p>
            </div>
        </a>
    </div>

    <!-- Reports -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/reports'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-info bg-opacity-10 text-info" style="width:48px;height:48px;">
                        <i class="fa-solid fa-chart-bar fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Reports</h5>
                </div>
                <p class="text-secondary mb-0 small">The ready-made dashboards, and building your own report by choosing columns, filters and totals.</p>
            </div>
        </a>
    </div>

    <!-- Admin First Steps -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-first-steps'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-danger bg-opacity-10 text-danger" style="width:48px;height:48px;">
                        <i class="fa-solid fa-screwdriver-wrench fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Admin First Steps</h5>
                </div>
                <p class="text-secondary mb-0 small">For a brand-new portal: the order to set things up in, so nothing is missed before you invite anyone.</p>
            </div>
        </a>
    </div>

    <!-- Disaster Recovery -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/disaster-recovery'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-warning bg-opacity-10 text-warning" style="width:48px;height:48px;">
                        <i class="fa-solid fa-life-ring fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Disaster Recovery</h5>
                </div>
                <p class="text-secondary mb-0 small">What to do if something goes badly wrong — backups, restoring, and who to contact.</p>
            </div>
        </a>
    </div>

    <!-- Getting Support -->
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-secondary bg-opacity-10 text-secondary" style="width:48px;height:48px;">
                        <i class="fa-solid fa-headset fa-lg"></i>
                    </span>
                    <h5 class="mb-0">Getting Support</h5>
                </div>
                <p class="text-secondary mb-0 small">How to report a problem, what information to include, and what happens next.</p>
            </div>
        </a>
    </div>

</div>

<!-- Need more help -->
<div class="card mt-5 border-0 bg-body-tertiary">
    <div class="card-body text-center py-4">
        <i class="fa-solid fa-headset fa-2x text-secondary mb-3"></i>
        <h5>Still need help?</h5>
        <p class="text-secondary mb-0">Contact your system administrator or raise a support request through your organisation's IT helpdesk.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
