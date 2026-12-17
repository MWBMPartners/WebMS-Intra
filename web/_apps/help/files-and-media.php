<?php
// Path: apps/help/files-and-media.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Files, Photos and Recordings
 * -----------------------------------------------------------------------------
 * Everyday guide to the shared library, photos, recordings and reading plans.
 * Written for everyday users, in ordinary words. A section is drawn only while
 * the app it describes is switched on for this portal, so nobody reads about a
 * button they do not have. Every sentence describes what the pages do; if a page
 * changes, change the matching sentence here in the same commit.
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$pageTitle   = 'Help - Files, Photos and Recordings';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Files, Photos and Recordings' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    'documents' => $on('documents'),
    'photos' => $on('photos'),
    'recordings' => $on('recordings'),
    'reading-plans' => $on('reading-plans'),
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-folder-open me-2"></i>Files, Photos and Recordings</h1>
        <p class="text-secondary mb-0">Documents, photo albums, recordings and reading plans.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($show['documents'] === true): ?><a href="#documents" class="badge text-bg-secondary text-decoration-none">Documents</a><?php endif; ?>
            <?php if ($show['photos'] === true): ?><a href="#photos" class="badge text-bg-secondary text-decoration-none">Photos</a><?php endif; ?>
            <?php if ($show['recordings'] === true): ?><a href="#recordings" class="badge text-bg-secondary text-decoration-none">Recordings (sermons, talks and music)</a><?php endif; ?>
            <?php if ($show['reading-plans'] === true): ?><a href="#reading-plans" class="badge text-bg-secondary text-decoration-none">Reading plans</a><?php endif; ?>
        </div>
    </div>
</div>

<?php if ($show['documents'] === true): ?>
<section id="documents" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-folder-open me-2 text-primary"></i>Documents</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A shared library of files such as forms, policies and handbooks, sorted into categories.</p>
    <h3 class="h5 mt-4">How to find and open a file</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('documents'), ENT_QUOTES, 'UTF-8'); ?>">Documents</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Look under a category, then press the file</strong><p class="mb-0 small text-secondary">A SharePoint, OneDrive or Google Drive icon means it opens in that service, and you may be asked to sign in there.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Only administrators add or change documents.</li>
        <li>You can only open files you are allowed to see.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['photos'] === true): ?>
<section id="photos" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-images me-2 text-primary"></i>Photos</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Photo albums from events and church life. Who can see an album depends on your role.</p>
    <h3 class="h5 mt-4">How to look at photos</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('photos'), ENT_QUOTES, 'UTF-8'); ?>">Photos</a> and press an album</strong><p class="mb-0 small text-secondary">You only see albums your role allows. "No albums visible to you yet" is normal for new members.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to upload one</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press Upload</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Choose the picture (JPEG, PNG or WebP)</strong><p class="mb-0 small text-secondary">The page tells you the biggest size allowed.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Choose an album, add a caption if you like, and choose who may see it</strong><p class="mb-0 small text-secondary">Choices run from public to administrators only, or "Inherit from album".</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Upload for review"</strong><p class="mb-0 small text-secondary">A moderator checks it before anyone sees it.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A moderator may reject a photo. Only upload pictures you took or have permission to share, and think about whether the people in them would be happy.</li>
        <li>Location details in a photo are removed from public downloads.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['recordings'] === true): ?>
<section id="recordings" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-podcast me-2 text-primary"></i>Recordings (sermons, talks and music)</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A library of audio and video recordings you can listen to or watch in the page.</p>
    <h3 class="h5 mt-4">How to find one</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('recordings'), ENT_QUOTES, 'UTF-8'); ?>">Recordings</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Filter by kind (audio or video), press a tag, or type words into the search</strong><p class="mb-0 small text-secondary">Tick "Search the words spoken inside recordings" to look through transcripts, where a recording has one.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press a recording to play it</strong><p class="mb-0 small text-secondary">The page also shows notes, scripture and topics, and the transcript if there is one.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Only administrators upload or change recordings.</li>
        <li>Your organisation may offer a podcast feed so you can follow recordings in a podcast app.</li>
        <li>A draft recording is only seen by its author and administrators.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"No media file or external address is attached"</strong> - the recording was set up without a file. Tell an administrator.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['reading-plans'] === true): ?>
<section id="reading-plans" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-book-bible me-2 text-primary"></i>Reading plans</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A reading for each day. The portal counts your streak of days in a row.</p>
    <h3 class="h5 mt-4">How to join and follow a plan</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('reading-plans'), ENT_QUOTES, 'UTF-8'); ?>">Reading Plans</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press a plan, then "Enroll in this plan"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Each day press "Mark today's reading done"</strong><p class="mb-0 small text-secondary">Your streak and recent activity show on the page.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Find your plans again under "My plans"</strong><p class="mb-0 small text-secondary"><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('reading-plans/my'), ENT_QUOTES, 'UTF-8'); ?>">My reading plans</a> shows progress as "Day x of y".</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>When you finish a plan it shows "Completed".</li>
        <li>Your administrators set the plans up.</li>
    </ul>
</section>
<?php endif; ?>

<?php if (in_array(true, $show, true) === false): ?>
<div class="alert alert-info">Nothing on this page is switched on for your portal yet. If you expected to see something here, ask your administrator.</div>
<?php endif; ?>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Still stuck?</h6>
        <p class="mb-0 small text-secondary">Ask the person who looks after your portal, or see <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
