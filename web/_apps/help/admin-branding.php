<?php
// Path: apps/help/admin-branding.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Branding and Logos
 * -----------------------------------------------------------------------------
 * Administrator guide: organisation details, the Logos page (three shapes, four looks, SVG and APNG upload checks), and the sign-in page message.
 * Written for administrators, in ordinary words. A section is drawn only while
 * the app it describes is switched on for this portal. Every sentence describes
 * what the pages do; if a page changes, change the matching sentence here in the
 * same commit. Shown to administrators only (see the gate below).
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$pageTitle   = 'Help - Branding and Logos';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'Branding and Logos' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🪞 These guides describe administrator screens, so a member who opens the address
//    is pointed at the everyday guides instead. (The screens themselves refuse
//    non-administrators too: this is courtesy, not the lock.)
if (App::isAdmin() === false): ?>
    <div class="alert alert-info">
        This guide is for portal administrators. The <a href="<?php echo htmlspecialchars(Site::url('help/getting-started'), ENT_QUOTES, 'UTF-8'); ?>">Getting Started guide</a> is the right page for you.
    </div>
<?php
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
    return;
endif;

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    // every section here is always drawn
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-palette me-2"></i>Branding and Logos</h1>
        <p class="text-secondary mb-0">Your organisation's name, colour and logos, including dark-mode, colour-blind-safe and moving versions.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#details" class="badge text-bg-secondary text-decoration-none">Name, colour and the small things</a>
            <a href="#logos" class="badge text-bg-secondary text-decoration-none">Logos</a>
        </div>
    </div>
</div>

<section id="details" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-pen me-2 text-primary"></i>Name, colour and the small things</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators only for the name, colour and logos (they change how the whole organisation looks). Any administrator can change the notice on the sign-in page.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>What people see around the portal: the name at the top, the colour of buttons and links, the copyright line at the foot of every page, and the little icon on the browser tab.</p>
    <h3 class="h5 mt-4">How to change the name, colour or copyright line</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/sites'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Organisations</a> and press "Edit" on the organisation</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Change "Organisation name", "Primary Colour" or "Copyright Organisation"</strong><p class="mb-0 small text-secondary">The name is also the portal's name on the sign-in page and in e-mails. Leave Copyright Organisation empty to use the organisation's name, even after you rename it. The portal picks white or dark words to go on your colour, and uses a lighter or darker shade where it needs to for reading.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Open "Advanced" for the browser-tab icon ("Favicon Path")</strong><p class="mb-0 small text-secondary">It is a web address or path to the icon. Leave it empty to use the standard one.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Save"</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to show a message on the sign-in page</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/organisation'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Settings, Organisation</a> and find "Notice on the sign-in page"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type your own words (plain text, up to 1,000 characters) or leave it empty to show the standard notice</strong><p class="mb-0 small text-secondary">A preview shows what people will read.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "Save notice"</strong><p class="mb-0 small text-secondary">It is this organisation's own notice. Saving the box empty removes it, and the organisation follows the installation's notice again. The portal keeps a record of sign-ins and changes, so if you write your own notice it is good to still say so.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>"Powered by" line</strong></div><div class="col-12 col-md-8">A small "Powered by WebMS-Intra" line shows at the foot of pages when an organisation uses its own look. Hide it on Settings, "Our church", "Hide the Powered by line at the bottom of pages?".</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Copyright start year</strong></div><div class="col-12 col-md-8">Settings, "Our church": the year the copyright line begins from.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Branding applies on the next page load; nothing needs clearing.</li>
        <li>The coloured times on calendar events and some marks drawn on the colour (for example a tick in a ticked box) are not adjusted.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>The browser still shows the old tab icon</strong> - Browsers keep icons for a long time. Close the tab and open it again, or clear the browser's saved pictures.</li>
    </ul>
</section>

<section id="logos" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-image me-2 text-primary"></i>Logos</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators only.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Replace WebMS-Intra's own logo with your organisation's. You can upload as many or as few as you like; anything you do not upload keeps showing WebMS-Intra's logo (or falls back to another of yours, see below).</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/sites'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Organisations</a> and press "Logos" on the organisation's card. If the page says logos cannot be set yet, the portal's upgrade is waiting: a global administrator runs it at <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/upgrade'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Upgrade</a>.</li>
        <li>The page is a grid. Down the side are three <strong>shapes</strong>; across are the <strong>looks</strong>.</li>
    </ul>
    <h3 class="h5 mt-4">How to add your logos</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Upload the "Normal" logo of each shape you want first</strong><p class="mb-0 small text-secondary">The other looks fall back to it whenever they are empty.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Optionally add a Dark mode, Colour-blind safe and Still version</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "Save logos"</strong><p class="mb-0 small text-secondary">If any file is refused, nothing at all is saved, and the page says which file and why. Fix it and press Save again.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to remove one</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press "Remove this one" under the picture, then "Save logos"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Removing a Normal logo also removes that shape's other looks</strong><p class="mb-0 small text-secondary">Because they would have nothing to fall back on.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Square logo</strong></div><div class="col-12 col-md-8">Just the emblem, no words. Used in the top bar instead of the WebMS-Intra emblem; your organisation's name is still written beside it.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Wide logo</strong></div><div class="col-12 col-md-8">Emblem and name side by side. Replaces both the emblem and the written name in the top bar.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Sign-in logo</strong></div><div class="col-12 col-md-8">Emblem and name, a little taller and less wide. Used on the sign-in screens. If you upload none, the Wide logo (or the Square one) is used there.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Normal</strong></div><div class="col-12 col-md-8">Used on light pages, and for every other look that is empty.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Dark mode</strong></div><div class="col-12 col-md-8">Light lettering for dark pages. If empty, the Normal logo is shown on a light patch.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Colour-blind safe</strong></div><div class="col-12 col-md-8">Shown when somebody turns on the colour-blind safe setting. If empty, the Normal logo is used.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Still image (for reduced motion)</strong></div><div class="col-12 col-md-8">Shown instead of a moving logo to people whose device asks for less motion. Optional. For a moving PNG the portal makes one itself; for a moving SVG, upload a still one here or the logo keeps moving.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li><strong>Best format: SVG.</strong> It stays sharp at every size and can move. A PNG with a see-through background also works, and so does a moving PNG (APNG). JPEG and WebP are accepted but cannot be see-through or move.</li>
        <li><strong>Size limits:</strong> an SVG can be up to 256 KB. Pictures can be up to 2 MB and 2048 pixels wide or tall.</li>
        <li><strong>Every SVG is checked and rewritten as you upload it.</strong> Anything that is not drawing is removed: scripts, links to other websites, and similar. A file that cannot be made safe is refused with the reason. This protects your members: a drawing file can otherwise carry hidden programs.</li>
        <li><strong>Moving SVGs can change only how things look:</strong> colour, size, position and see-through-ness. No step may be faster than 0.2 seconds. A file with a lot of animation or very many pieces is refused.</li>
        <li><strong>Please avoid fast flashing.</strong> Some people can be made ill by it. Keep a moving logo gentle.</li>
        <li>People whose device asks for reduced motion are shown the Still version, so a still image is a kindness worth uploading for any moving logo.</li>
        <li>A moving PNG is checked piece by piece and put back together by the portal; one that is damaged or too large is refused.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"A file was refused"</strong> - Read the reason shown. Typical reasons: too large, not a real picture, an SVG that has scripts or outside links, an animation that changes something other than how it looks, or a step faster than 0.2 seconds. Re-export the logo from your drawing program as a plain SVG and try again.</li>
        <li><strong>The dark-mode logo looks wrong</strong> - If you upload no Dark mode logo, the Normal one is shown on a light patch. Upload a light-lettered version to avoid the patch.</li>
        <li><strong>The sign-in page shows the wrong logo</strong> - Sign-in uses the Sign-in logo, then the Wide one, then the Square one. Upload the one you want.</li>
    </ul>
</section>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Related guides</h6>
        <ul class="mb-2 small"><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-apps'), ENT_QUOTES, 'UTF-8'); ?>">Apps and Organisations</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-settings'), ENT_QUOTES, 'UTF-8'); ?>">How Settings Works</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin#site-branding'), ENT_QUOTES, 'UTF-8'); ?>">Admin Guide: Site Branding</a></li></ul>
        <p class="mb-0 small text-secondary">Still stuck? See <a href="<?php echo htmlspecialchars(Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
