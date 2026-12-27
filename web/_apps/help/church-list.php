<?php
// Path: _apps/help/church-list.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Adventist church organisation list
 * -----------------------------------------------------------------------------
 * Administrator guide to Admin, Integrations, Adventist church organisation list
 * (D-298) and the members' page it can fill. Every sentence describes what the
 * pages do: when they change, change the matching sentence here in the same
 * commit. Shown to administrators only (see the gate below).
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    1.6.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$pageTitle   = 'Help - Adventist church organisation list';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'Adventist organisation list' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🪞 A guide to an administrator screen: a member who opens the address is pointed at
//    the everyday guide instead. (The screens themselves refuse non-administrators too.)
if (App::isAdmin() === false): ?>
    <div class="alert alert-info">
        This guide is for portal administrators. The <a href="<?php echo htmlspecialchars(Site::url('help/getting-started'), ENT_QUOTES, 'UTF-8'); ?>">Getting Started guide</a> is the right page for you.
    </div>
<?php
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
    return;
endif;

$link = static fn (string $path): string => htmlspecialchars(Site::url($path), ENT_QUOTES, 'UTF-8');
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-church me-2" aria-hidden="true"></i>Adventist church organisation list</h1>
        <p class="text-secondary mb-0">Showing members which union and conference your church belongs to.</p>
    </div>
    <a href="<?php echo $link('help'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">Back to Help Centre</a>
</div>

<div class="portal-card p-4 mb-4">
    <h2 class="h4 mb-3">What it is, and what it is not</h2>
    <p>The Seventh-day Adventist Church publishes a list of its organisations: the world church, its divisions, unions and
        conferences. This portal can copy that list and use it to show where your organisation belongs.</p>
    <ul class="mb-0">
        <li><strong>We found no terms of use for this list.</strong> Whether to use it is your decision.</li>
        <li>It has no local churches, addresses, contacts or schools, and this portal is not the church speaking.</li>
        <li>It is for church organisations only, and it is <strong>off</strong> until you switch it on.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4">
    <h2 class="h4 mb-3">Setting it up</h2>
    <ol>
        <li>Open <a href="<?php echo $link('admin/integrations/church-list'); ?>">Admin, Integrations, Adventist church organisation list</a>
            and press <strong>Switch on for this organisation</strong>.</li>
        <li>Search for part of a name, for example your conference. Press <strong>We belong to this one</strong> (for a church, the
            conference or mission above it) or, for a conference, mission or union office, <strong>This is us</strong>.</li>
        <li>Check the chain that appears, then press <strong>Show members this page</strong>. Members then see it under
            <a href="<?php echo $link('our-place'); ?>">Our place in the church</a>. Until then they see nothing.</li>
    </ol>
    <p class="mb-0">You can stop showing it, remove your choice or switch the list off at any time.</p>
</div>

<div class="portal-card p-4 mb-4">
    <h2 class="h4 mb-3">Checking, and changes to the list</h2>
    <ul class="mb-0">
        <li>The portal checks the list about once a month, through the scheduled job that brings in outside calendars. If that job
            is not set up, press <strong>Check now</strong> (at most once an hour for the whole installation).</li>
        <li>If a check fails, or the new list is much shorter than the last, the earlier copy is kept and the page says so.</li>
        <li><strong>Members see what you accepted, not the latest list.</strong> When the list differs, the page shows the new
            version: press <strong>Accept the change</strong> or <strong>Keep ours</strong>.</li>
        <li>The members' page says when the list was last checked, and says it may be out of date if that was long ago.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4">
    <h2 class="h4 mb-3">What is sent, and withholding it</h2>
    <p>Only the request for the list leaves this server. Nothing about your organisation or any person is sent, and members'
        browsers contact nobody for it.</p>
    <p class="mb-0">A global administrator can <strong>withhold</strong> the list from every organisation on the installation.
        While it is withheld nobody is asked and the members' page is hidden.</p>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
