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

<?php
// 🔎 Searching the topics (#1263 F18). A plain GET form, matched on the server against each
//    topic's title and summary, so it works with no script. `?q[]=x` is an array, not text,
//    and is treated as no search rather than thrown at trim().
$helpQuery = (isset($_GET['q']) === true && is_string($_GET['q']) === true)
    ? mb_substr(trim($_GET['q']), 0, 100)
    : '';
$helpTopicsShown = 0;
?>
<form method="get" action="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="mb-4" role="search">
    <label for="helpSearch" class="form-label visually-hidden"><?php echo htmlspecialchars(t('help.search_label'), ENT_QUOTES, 'UTF-8'); ?></label>
    <div class="input-group">
        <input type="search" class="form-control" id="helpSearch" name="q" maxlength="100"
               value="<?php echo htmlspecialchars($helpQuery, ENT_QUOTES, 'UTF-8'); ?>"
               placeholder="<?php echo htmlspecialchars(t('help.search_label'), ENT_QUOTES, 'UTF-8'); ?>">
        <button type="submit" class="btn btn-outline-primary"><?php echo htmlspecialchars(t('help.search_button'), ENT_QUOTES, 'UTF-8'); ?></button>
    </div>
</form>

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

<?php
// 🗂️ The topics, under plain headings. `apps` lists the apps a guide is about: the card is shown
//    only while at least one of them is switched on for this portal, so nobody is pointed at a guide
//    for something they do not have. An empty list means the guide is about the portal itself and is
//    always shown. Colours and icons are only decoration.
$helpIsOn = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$helpGroups = [
    'Start here' => [
        ['getting-started', 'Getting Started', 'fa-rocket', 'primary', 'Logging in, navigating the portal, first-time setup, and personalising your experience.', []],
        ['signing-in', 'Signing In and Staying Secure', 'fa-right-to-bracket', 'success', 'Passwords, forgotten passwords, two-step sign-in, backup codes and passkeys.', []],
        ['my-account', 'My Account', 'fa-user-gear', 'info', 'Your profile, language, notifications, privacy choices, and downloading or erasing your data.', []],
        ['finding-things', 'Finding Your Way Around', 'fa-compass', 'warning', 'The top bar, the Apps menu, the Dashboard and where to search.', []],
        ['phone-and-offline', 'Phone, App and Offline Use', 'fa-mobile-screen', 'secondary', 'Putting the portal on your phone, and what happens when your connection drops.', []],
    ],
    'Calendar, news and people' => [
        ['calendar', 'Calendar', 'fa-calendar-days', 'primary', 'Viewing events, RSVPing, and subscribing from your own calendar app.', ['calendar']],
        ['noticeboard', 'Noticeboard', 'fa-thumbtack', 'warning', 'The visual poster wall: seeing posters and, where allowed, adding them.', ['noticeboard']],
        ['news-and-updates', 'News, Praise and Live Streams', 'fa-bullhorn', 'danger', 'Announcements, newsletters, sharing praise and watching a livestream.', ['announcements', 'newsletter', 'praise', 'livestream']],
        ['people-and-community', 'People and Community', 'fa-address-book', 'success', 'The directory, milestones and leadership, and what you choose to share.', ['directory', 'milestones', 'leadership']],
        ['small-groups', 'Small Groups', 'fa-people-group', 'info', 'Groups, classes and Bible studies: joining, meeting rolls, and who sees the meeting address.', ['small-groups']],
        ['prayer-requests', 'Prayer Requests', 'fa-hands-praying', 'primary', 'Asking for prayer, praying for others, and keeping things private.', ['prayer-requests']],
        ['translations', 'Translations', 'fa-language', 'secondary', 'Changing your language and translating the things you read.', ['translation']],
    ],
    'Serving and planning' => [
        ['serving-and-planning', 'Serving and Planning', 'fa-clipboard-user', 'success', 'Tasks, the duty roster and swaps, service plans, room booking and attendance.', ['tasks', 'rota', 'service-plans', 'resources', 'attendance', 'worship']],
        ['venues', 'Venue Bookings', 'fa-building-columns', 'primary', 'Recording bookings of a building you hire, hire agreements and invoices.', ['venues']],
        ['forms', 'Forms Builder', 'fa-clipboard-list', 'success', 'Building your own forms, publishing them, and reviewing the answers.', ['forms']],
        ['assets', 'Asset Tracker', 'fa-boxes-stacked', 'info', 'Keeping track of equipment, loans, maintenance and licences.', ['assets']],
        ['children-visitors-and-care', 'Children, Visitors and Pastoral Care', 'fa-children', 'danger', "Children's check-in, visitor follow-up, discipleship pathways, the decision card and the care register.", ['kids', 'visitors', 'discipleship', 'salvation', 'care']],
    ],
    'Files and media' => [
        ['files-and-media', 'Files, Photos and Recordings', 'fa-folder-open', 'primary', 'Documents, photo albums, recordings and reading plans.', ['documents', 'photos', 'recordings', 'reading-plans']],
        ['linked-files', 'Linking Files from OneDrive and Google Drive', 'fa-link', 'primary', 'Adding a file from your own OneDrive or Google Drive to Documents as a link, and what the sharing warning means.', ['documents']],
    ],
    'Money' => [
        ['giving-and-pledges', 'Giving and Pledges', 'fa-hand-holding-dollar', 'success', 'Your giving record, year-end statements, Gift Aid and project pledges.', ['giving', 'projects']],
        ['expenses', 'Expenses', 'fa-receipt', 'success', 'Submitting expense claims, uploading receipts, tracking statuses, and understanding the workflow.', ['expenses']],
        ['approvals', 'Approvals', 'fa-check-double', 'warning', 'For approvers: reviewing claims, making decisions, and leaving comments.', ['approvals', 'expenses']],
        ['treasury', 'Treasury', 'fa-money-bill-wave', 'info', 'For treasury staff: recording reimbursements, payment references, and generating PDFs.', ['expenses']],
        ['reports', 'Reports', 'fa-chart-bar', 'info', 'The ready-made dashboards, and building your own report.', ['reports']],
        ['attendance', 'Attendance', 'fa-chart-column', 'info', 'Types and classes, recording, finding records, charts and comparisons, the spreadsheet of totals and the PDF report.', ['attendance']],
    ],
    'Answers and support' => [
        ['faq', 'FAQ', 'fa-comments', 'secondary', 'Frequently asked questions covering login issues, expenses, permissions, and more.', []],
        ['support', 'Getting Support', 'fa-headset', 'secondary', 'How to report a problem, what information to include, and what happens next.', []],
    ],
    'For administrators' => [
        ['admin-first-steps', 'Admin First Steps', 'fa-screwdriver-wrench', 'danger', 'For a brand-new portal: the order to set things up in.', []],
        ['admin-people-and-roles', 'People, Roles and Access', 'fa-users-gear', 'danger', 'Adding people, inviting them, choosing roles and who can open what, merging duplicates, and leavers.', []],
        ['denomination', 'Choosing Your Denomination', 'fa-church', 'danger', 'Telling the portal what kind of church you are, what it can then offer to set up, and where the choice is used.', []],
        ['admin-settings', 'How Settings Works', 'fa-sliders', 'danger', 'Finding and changing settings, locked items, handing a page to somebody else, and Advanced.', []],
        ['admin-apps', 'Apps and Organisations', 'fa-cubes', 'danger', 'Switching parts of the portal on and off, and running more than one organisation.', []],
        ['admin-branding', 'Branding and Logos', 'fa-palette', 'danger', 'Your name, colour and logos, including dark-mode and moving logos.', []],
        ['admin-sign-in', 'Sign-in and Who Gets In', 'fa-right-to-bracket', 'danger', 'Password rules, two-step sign-in, Microsoft 365 and Google, roles from groups, directory sync.', []],
        ['admin-integrations', 'Connecting Other Services', 'fa-plug', 'danger', 'E-mail, Microsoft Teams, Zoom, chat alerts and links to SharePoint and Google Drive files.', []],
        ['church-list', 'Adventist Church List', 'fa-sitemap', 'danger', 'Showing where your church sits in the Adventist organisation: setting it up, what is sent and withholding it.', []],
        ['uk-services', 'UK Government Services', 'fa-landmark', 'danger', 'Bank holidays, GOV.UK pages and Ordnance Survey postcode look-ups: what each does, what it costs and what it sends.', []],
        ['admin-api-and-alerts', 'API, Webhooks and Notifications', 'fa-code', 'danger', 'API keys and documentation, webhooks, phone notifications and text messages.', []],
        ['admin-safety', 'Keeping the Portal Safe', 'fa-life-ring', 'danger', 'Backups, upgrades, scheduled jobs, health pages and the emergency shutdown button.', []],
        ['admin-privacy', 'Privacy, Keeping Data and Erasure', 'fa-user-shield', 'danger', 'How long things are kept, erasure requests, outside companies and your Privacy page.', []],
        ['admin-running-the-portal', 'Day-to-Day Running', 'fa-list-check', 'danger', 'A tour of the other administrator screens: moderation, workflows, reports, care and the public website.', []],
        ['admin', 'Admin Guide', 'fa-gear', 'danger', 'The longer reference: groups and departments, giving records and erasure, SMTP and Microsoft 365 mail, and more.', []],
        ['calendar-imports', 'Outside Calendars', 'fa-file-import', 'primary', 'For administrators: copying events in from outside calendars.', ['calendar']],
        ['disaster-recovery', 'Disaster Recovery', 'fa-life-ring', 'warning', 'What to do if something goes badly wrong: backups, restoring, and who to contact.', []],
    ],
];
?>
<!-- Help Topic Cards, under headings -->
<?php foreach ($helpGroups as $helpGroupTitle => $helpTopics):
    // 🪞 The administrator guides describe screens members cannot open, so their cards are shown to
    //    administrators only. (The pages themselves tell a member who opens one that it is for
    //    administrators; this is a courtesy, not the lock.)
    if ($helpGroupTitle === 'For administrators' && \Portal\Core\App::isAdmin() === false) {
        continue;
    }
    $helpShown = array_values(array_filter($helpTopics, static function (array $t) use ($helpIsOn, $helpQuery): bool {
        if ($helpQuery !== '' && mb_stripos($t[1] . ' ' . $t[4], $helpQuery) === false) {
            return false;
        }
        if ($t[5] === []) {
            return true;
        }
        foreach ($t[5] as $helpAppSlug) {
            if ($helpIsOn($helpAppSlug) === true) {
                return true;
            }
        }
        return false;
    }));
    if ($helpShown === []) {
        continue;
    }
    $helpTopicsShown += count($helpShown);
?>
<h2 class="h5 mt-5 mb-3"><?php echo htmlspecialchars($helpGroupTitle, ENT_QUOTES, 'UTF-8'); ?></h2>
<div class="row g-4">
    <?php foreach ($helpShown as $helpTopic): ?>
    <div class="col-12 col-sm-6 col-lg-4">
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/' . $helpTopic[0]), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
            <div class="portal-card portal-card-branded h-100 p-4">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-<?php echo htmlspecialchars($helpTopic[3], ENT_QUOTES, 'UTF-8'); ?> bg-opacity-10 text-<?php echo htmlspecialchars($helpTopic[3], ENT_QUOTES, 'UTF-8'); ?>" style="width:48px;height:48px;">
                        <i class="fa-solid <?php echo htmlspecialchars($helpTopic[2], ENT_QUOTES, 'UTF-8'); ?> fa-lg"></i>
                    </span>
                    <h5 class="mb-0"><?php echo htmlspecialchars($helpTopic[1], ENT_QUOTES, 'UTF-8'); ?></h5>
                </div>
                <p class="text-secondary mb-0 small"><?php echo htmlspecialchars($helpTopic[4], ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
        </a>
    </div>
    <?php endforeach; ?>
</div>
<?php endforeach; ?>

<?php if ($helpQuery !== '' && $helpTopicsShown === 0): ?>
<p class="alert alert-info" role="status" data-help-no-match>
    <?php echo htmlspecialchars(t('help.search_none'), ENT_QUOTES, 'UTF-8'); ?>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(t('help.search_clear'), ENT_QUOTES, 'UTF-8'); ?></a>
</p>
<?php endif; ?>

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
