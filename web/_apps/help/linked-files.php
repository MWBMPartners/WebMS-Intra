<?php
// Path: _apps/help/linked-files.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre — Linking files from Microsoft and Google 🔗
 * -----------------------------------------------------------------------------
 * For the administrators who add a file from OneDrive, SharePoint or Google
 * Drive to Documents as a link, and for the global administrator who sets it
 * up. Says plainly what is kept, what the portal can and cannot do, what the
 * sharing warning means, and what to check the first time (the feature could
 * not be tried against the real companies where it was written).
 *
 * @package    Portal\Help
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    1.0.0
 */

declare(strict_types=1);

use Portal\Core\Site;

$pageTitle   = 'Help - Linking files';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'Linking files' => ''];
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-link me-2"></i>Linking files from Microsoft and Google</h1>
        <p class="text-secondary mb-0">Put a file from OneDrive, SharePoint or Google Drive in Documents without copying it.</p>
    </div>
    <a href="<?php echo $h(Site::url('help')); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<section class="mb-5">
    <h2 class="h4 mb-3">What it does</h2>
    <p>An administrator picks a file in their own Microsoft or Google account. Documents then shows it like any other document, with
        a button that opens the file at Microsoft or Google. The portal keeps <strong>only the file's web address, its name, size and
        type, and a title</strong>. It does not keep a copy, so the file is always the current one and nothing goes out of date.</p>
    <p><strong>It never changes who can open a file.</strong> It asks Microsoft and Google for read-only permission, so even if
        something went wrong they would refuse. If members cannot open a file, the owner has to change its sharing.</p>
</section>

<section class="mb-5">
    <h2 class="h4 mb-3">Adding a link</h2>
    <ol>
        <li>Go to <strong>My Account, Linking files</strong> and press <strong>Connect</strong> next to Microsoft or Google. The company asks you to agree. You only do this once.</li>
        <li>On <strong>Documents</strong> press <strong>Link a file</strong> and choose the file. For Microsoft you browse or search your own OneDrive. For Google, Google's own window opens and you pick the file in it.</li>
        <li>The portal asks the company who can already open the file and shows you the answer. If anybody with the link can open it, you just add it. Otherwise you see a warning, and must tick a box to say you have read it.</li>
        <li>Give it a title and a category, and add it.</li>
    </ol>
    <p>Administrators can link files, and so can anybody holding the "Link files into Documents" permission (the Document Linker role, which nobody holds until an organisation grants it; see Admin, Roles). Each person connects their own account. A link can be deleted like any document, by an administrator.</p>
</section>

<section class="mb-5">
    <h2 class="h4 mb-3">What the warning means</h2>
    <p>Everybody who signs in to this organisation can see Documents, so the question is whether they can <em>open</em> a linked file.
        The portal can only go by what Microsoft or Google says about the file's sharing:</p>
    <ul>
        <li><strong>Anybody with the link</strong>: no warning. Members can open it, and so can anyone else who gets the address.</li>
        <li><strong>Only people in the owner's company or school</strong>: members outside it will be refused. The portal cannot tell who your members are at their companies, so it always warns.</li>
        <li><strong>Only named people</strong>: most members will be refused.</li>
        <li><strong>Not known</strong>: the company would not say. Google shows a file's sharing list only to people who can edit it, so a file you can only read often shows as not known.</li>
    </ul>
    <p>The answer is a snapshot of when it was checked. Sharing changes, so the shield button beside a linked document checks again
        (using your own connection, so it works only if your own account can see the file).</p>
    <p>To fix a warning, ask the file's owner to share it with the people who need it. Do not share it more widely than the file's owner is happy with.</p>
</section>

<section class="mb-5">
    <h2 class="h4 mb-3">What it can and cannot reach</h2>
    <ul>
        <li><strong>Microsoft</strong>: files in your own OneDrive (the permission is <code>Files.Read</code>). A work or school OneDrive is kept in SharePoint, so those files work. A SharePoint team site's document library that is not in your OneDrive cannot be browsed: that would need a wider permission, <code>Files.Read.All</code>, which this feature does not ask for unless a global administrator has chosen "Wider reading" (Admin, Integrations, Linking files). Even then the portal does not yet list other libraries for you to browse: the wider permission only lets it describe a file you can open elsewhere.</li>
        <li><strong>Google</strong>: only the files you pick in Google's window (the permission is <code>drive.file</code>). The portal cannot see the rest of your Drive.</li>
        <li>Folders cannot be linked, only files.</li>
        <li>If you leave, or your account is disconnected, links already added stay. Opening one depends only on the company and the member's own access.</li>
    </ul>
</section>

<section class="mb-5">
    <h2 class="h4 mb-3">Setting it up (global administrators)</h2>
    <p>Go to <strong>Admin, Linking files</strong>. It is off until you switch it on and give it each company's app details. Register one app with each company, and give both the return address shown on that page.</p>
    <ul>
        <li><strong>Microsoft</strong> (Entra admin centre, App registrations): add a <em>Web</em> redirect with the return address, create a client secret, and give the app only the delegated permissions <code>Files.Read</code> and <code>offline_access</code> (plus <code>Files.Read.All</code> and <code>Sites.Read.All</code> if "Wider reading" is chosen).</li>
        <li><strong>Google</strong> (Google Cloud console): turn on the Google Drive API and the Google Picker API, create an OAuth client for a web application with the return address, create a browser key restricted to this portal's web address, and ask on the consent screen for only <code>drive.file</code>. The project number goes in the last box.</li>
    </ul>
    <p>Linking is named on the Privacy pages as soon as it is switched on, so people can see which companies are involved.</p>
</section>

<section class="mb-5">
    <h2 class="h4 mb-3">The first time, please check</h2>
    <p>This feature was built and tested against stand-ins for Microsoft and Google that answer in the shapes their documentation
        describes. It has not yet been tried against the real companies, so on first use please check:</p>
    <ul>
        <li>Microsoft: that a file in your OneDrive can be chosen, and that its warning matches how you shared it.</li>
        <li>Google: that Google's window opens (a browser blocking it, or a missing picker key, shows as "Google's picker could not be loaded"), and that the file you picked is added.</li>
    </ul>
    <p>Tell the people who run the portal if either does not behave like this.</p>
</section>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
