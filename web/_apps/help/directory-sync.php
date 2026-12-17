<?php
// Path: apps/help/directory-sync.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre — Directory sync guide 🔄
 * -----------------------------------------------------------------------------
 * Plain-English guide for administrators: what directory sync does, what to set
 * up at Microsoft or Google first, the preview, turning it on, and what it will
 * never do.
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version    1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$pageTitle   = 'Help - Directory sync';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Directory sync' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-people-arrows me-2"></i>Directory sync Guide</h1>
        <p class="text-secondary mb-0">Keep your people list in step with your Microsoft 365 or Google Workspace directory. For administrators.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<section id="overview" class="mb-5">
    <h2 class="h4 mb-3">What it does</h2>
    <p>
        If your organisation keeps its people in Microsoft 365 or Google Workspace, directory sync reads that list and keeps the portal in step:
    </p>
    <ul>
        <li><strong>New people</strong> in the directory get a portal account. They have no password and no role. They sign in with Microsoft or Google, and an administrator gives them their roles as usual.</li>
        <li><strong>People who leave</strong> the directory (or whose directory account is turned off) are <strong>switched off</strong> after a waiting time. They can no longer sign in. Nothing is deleted.</li>
        <li><strong>People who come back</strong> are switched on again, but only if the sync was the one that switched them off.</li>
    </ul>
</section>

<section id="safety" class="mb-5">
    <h2 class="h4 mb-3">What it will never do</h2>
    <ul>
        <li>It never runs by itself until an administrator turns it on, and it cannot be turned on until you have seen a preview.</li>
        <li>It never deletes anybody.</li>
        <li>It never switches off an administrator.</li>
        <li>It never brings back someone an administrator switched off, someone who was offboarded (use Rehire for them), or someone with a waiting erasure request.</li>
        <li>It never touches erased accounts, accounts that were merged into another, or people who belong to other organisations.</li>
        <li>If an unusually large share of people would be switched off at once, it switches nobody off and tells you.</li>
    </ul>
</section>

<section id="microsoft" class="mb-5">
    <h2 class="h4 mb-3">Setting up Microsoft 365</h2>
    <ol>
        <li>In the Microsoft Entra admin centre, register a new app for the portal.</li>
        <li>Under API permissions, add the <strong>application</strong> permission <code>User.Read.All</code>.</li>
        <li>Choose <strong>Grant admin consent</strong>. A Microsoft administrator must do this.</li>
        <li>Create a client secret and copy it straight away.</li>
        <li>In the portal go to Admin, Integrations, Directory sync. Choose Microsoft 365 and enter the tenant ID, client ID and secret.</li>
    </ol>
</section>

<section id="google" class="mb-5">
    <h2 class="h4 mb-3">Setting up Google Workspace</h2>
    <ol>
        <li>In the Google Cloud console, create a service account and download its JSON key.</li>
        <li>Turn on domain-wide delegation for it.</li>
        <li>In the Google Admin console, authorise the service account's client ID for the scope <code>https://www.googleapis.com/auth/admin.directory.user.readonly</code>.</li>
        <li>In the portal, choose Google Workspace, type the e-mail address of a Google administrator for it to act as, and paste the whole JSON key.</li>
    </ol>
</section>

<section id="preview" class="mb-5">
    <h2 class="h4 mb-3">Preview, then turn on</h2>
    <p>
        Press <strong>Preview</strong>. The portal reads the directory and lists who would be created, who would be switched off (now, or after the waiting time),
        who would be switched back on, and who is left alone and why. A preview changes nothing.
    </p>
    <p>
        When you are happy, tick <strong>Turn on directory sync</strong> and save. From then on it runs every night, and you can press <strong>Run now</strong> at any time.
        If you change the directory, the keys or the administrator e-mail, the sync turns itself off and needs a new preview.
    </p>
    <p>
        The waiting time (hours) stops a short glitch in the directory from switching people off. The safety limit (per cent) stops a mistake in the directory from switching off a large part of the congregation.
        If a run is stopped by the safety limit, check the preview. If it is right, tick the box next to Run now to accept it.
    </p>
</section>

<section id="problems" class="mb-5">
    <h2 class="h4 mb-3">If something goes wrong</h2>
    <p>
        The last ten runs are listed at the bottom of the Directory sync page, with a plain reason when one did not complete.
        "Refused the sign-in" usually means a wrong secret or key. "Refused to list people" usually means the permission was not approved by an administrator.
        In every case nothing was changed.
    </p>
</section>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
