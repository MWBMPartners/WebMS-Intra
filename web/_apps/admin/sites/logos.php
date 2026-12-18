<?php
// Path: _apps/admin/sites/logos.php
/**
 * -----------------------------------------------------------------------------
 * Admin — An organisation's logos 🖼️
 * -----------------------------------------------------------------------------
 * A grid: one row for each of the three logo shapes, one column for each look
 * (normal, dark mode, colour-blind safe, and a still image for people who ask
 * their device for less motion). Each cell shows what is there, lets the
 * administrator choose a file and tick Remove. Saved by logos-save.php.
 *
 * Previews are read straight from the table for THIS organisation (not the
 * organisation the administrator has open), through the same bare-name address
 * the pages use. What the pages choose from these is Site::logoFor(); nothing
 * here decides that.
 *
 * @package   Portal\App\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\OrganisationLogo;
use Portal\Core\PngInspector;
use Portal\Core\Site;
use Portal\Core\SvgSanitiser;

if (App::isUmbrellaAdmin() === false) {
    http_response_code(403);
    echo t('error.umbrella_admin_only');
    exit();
}

$db     = $mysqli;
$siteId = (int) ($_GET['site'] ?? 0);
if ($siteId <= 0) {
    header('Location: ' . Site::url('admin/sites'), true, 302);
    exit();
}
$stmt = $db->prepare('SELECT `siteID`, `siteName` FROM `tblSites` WHERE `siteID` = ? LIMIT 1');
$stmt->bind_param('i', $siteId);
$stmt->execute();
$siteInfo = $stmt->get_result()->fetch_assoc();
$stmt->close();
if ($siteInfo === null) {
    $_SESSION['flash_msg']  = 'That organisation was not found.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/sites'), true, 302);
    exit();
}

// What is stored, for the previews.
$have = [];
$tableReady = true;
try {
    $stmt = $db->prepare('SELECT `shape`, `mode`, `fileName`, `isAnimated` FROM `tblSiteLogos` WHERE `siteID` = ?');
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $have[$r['shape'] . '/' . $r['mode']] = [
            'url'      => OrganisationLogo::addressForName((string) $r['fileName']),
            'animated' => (int) $r['isAnimated'] === 1,
        ];
    }
    $stmt->close();
} catch (\mysqli_sql_exception $e) {
    $tableReady = false;
}

$flashMsg  = $_SESSION['flash_msg'] ?? '';
$flashType = $_SESSION['flash_type'] ?? 'info';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

$shapes = [
    'square' => ['Square logo', 'Just the emblem, with no words. Used in the top bar instead of the WebMS-Intra emblem; your organisation\'s name is still written beside it.'],
    'wide'   => ['Wide logo', 'Emblem and name together, side by side. Replaces both the emblem and the written name in the top bar.'],
    'signin' => ['Sign-in logo', 'Emblem and name, a little taller and less wide. Used on the sign-in screens. If you upload none, the Wide logo (or the Square one) is used there.'],
];
$looks = [
    'normal' => ['Normal', 'Used on light pages, and as the fallback for every other look.', ''],
    'dark'   => ['Dark mode', 'Light lettering for dark pages. If empty, the Normal logo is shown on a light patch.', 'bg-dark'],
    'cb'     => ['Colour-blind safe', 'Shown when somebody turns on the colour-blind safe setting. If empty, the Normal logo is used.', ''],
    'still'  => ['Still image (for reduced motion)', 'Shown instead of a moving logo to people whose device asks for less motion. Optional. For a moving PNG the portal makes one itself; for a moving SVG, upload one here or the logo keeps moving.', ''],
];

$siteName    = htmlspecialchars((string) $siteInfo['siteName'], ENT_QUOTES, 'UTF-8');
$pageTitle   = 'Logos — ' . $siteInfo['siteName'];
$pageSection = 'admin';
$breadcrumbs = ['Admin' => Site::url('admin'), 'Organisations' => Site::url('admin/sites'), $siteInfo['siteName'] . ' Logos' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h1 class="h3 mb-0"><i class="fa-solid fa-image me-2" aria-hidden="true"></i> <?php echo $siteName; ?> — Logos</h1>
    <a href="<?php echo htmlspecialchars(Site::url('admin/sites'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm btn-outline-secondary">
        <i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i> Back to organisations
    </a>
</div>

<?php if ($flashMsg !== ''): ?>
<div class="alert alert-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?>" role="alert">
    <?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?>
</div>
<?php endif; ?>

<?php if ($tableReady === false): ?>
<div class="alert alert-warning" role="alert">
    Logos cannot be set yet: the portal's database has not been upgraded. A global administrator can do that at Admin, Upgrade.
</div>
<?php else: ?>

<div class="card mb-4">
    <div class="card-body">
        <p class="mb-2"><strong>If you upload nothing, WebMS-Intra uses its own logo.</strong> You can add as many or as few as you like.</p>
        <ul class="small mb-2">
            <li><strong>Best format: SVG</strong> (sharp at every size, and can be animated). A PNG with a see-through background also works, and a moving PNG (APNG) too. JPEG and WebP are accepted but cannot be see-through or animated.</li>
            <li>Size: SVG up to <?php echo (int) (SvgSanitiser::MAX_BYTES / 1024); ?> KB. Pictures up to 2 MB and <?php echo PngInspector::MAX_DIMENSION; ?> pixels wide or tall.</li>
            <li><strong>Every SVG is checked and rewritten when you upload it.</strong> Scripts, links to other websites and anything else that is not drawing are removed, and a file that cannot be made safe is refused with the reason. Moving SVGs may only change how things look (colour, size, position, opacity), and no step may be faster than <?php echo SvgSanitiser::MIN_DURATION; ?> seconds.</li>
            <li>Upload the <strong>Normal</strong> logo first. The other looks use it whenever they are empty. Removing a Normal logo also removes that shape's other looks.</li>
            <li>Please avoid fast flashing. Some people can be made ill by it. A moving logo should be gentle.</li>
        </ul>
    </div>
</div>

<form method="post" enctype="multipart/form-data" action="<?php echo htmlspecialchars(Site::url('admin/sites/logos/save'), ENT_QUOTES, 'UTF-8'); ?>">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <input type="hidden" name="siteID" value="<?php echo (int) $siteId; ?>">

    <div class="row g-3">
    <?php foreach ($shapes as $shapeKey => [$shapeTitle, $shapeHelp]): ?>
        <div class="col-12">
            <div class="card">
                <div class="card-header"><strong><?php echo htmlspecialchars($shapeTitle, ENT_QUOTES, 'UTF-8'); ?></strong>
                    <div class="small text-muted"><?php echo htmlspecialchars($shapeHelp, ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                    <?php foreach ($looks as $modeKey => [$lookTitle, $lookHelp, $previewBg]): ?>
                        <?php
                        $cell   = $have[$shapeKey . '/' . $modeKey] ?? null;
                        $idBase = 'logo-' . $shapeKey . '-' . $modeKey;
                        ?>
                        <div class="col-12 col-md-6 col-xl-3">
                            <label class="form-label fw-semibold" for="<?php echo $idBase; ?>"><?php echo htmlspecialchars($lookTitle, ENT_QUOTES, 'UTF-8'); ?></label>
                            <div class="border rounded p-2 mb-2 d-flex align-items-center justify-content-center <?php echo $previewBg === 'bg-dark' ? 'bg-dark' : 'bg-body-tertiary'; ?>" style="min-height:5rem;">
                                <?php if ($cell !== null && $cell['url'] !== null): ?>
                                    <img src="<?php echo htmlspecialchars($cell['url'], ENT_QUOTES, 'UTF-8'); ?>" alt="Current <?php echo htmlspecialchars(strtolower($shapeTitle) . ', ' . strtolower($lookTitle), ENT_QUOTES, 'UTF-8'); ?>" style="max-height:4rem;max-width:100%;">
                                <?php else: ?>
                                    <span class="small text-muted">Nothing uploaded</span>
                                <?php endif; ?>
                            </div>
                            <?php if ($cell !== null && $cell['animated'] === true): ?>
                                <span class="badge text-bg-info mb-1">Moving</span>
                            <?php endif; ?>
                            <input type="file" class="form-control form-control-sm" id="<?php echo $idBase; ?>"
                                   name="logo[<?php echo $shapeKey; ?>][<?php echo $modeKey; ?>]"
                                   accept="image/svg+xml,image/png,image/jpeg,image/webp,.svg,.png,.jpg,.jpeg,.webp"
                                   aria-describedby="<?php echo $idBase; ?>-help">
                            <div class="form-text" id="<?php echo $idBase; ?>-help"><?php echo htmlspecialchars($lookHelp, ENT_QUOTES, 'UTF-8'); ?></div>
                            <?php if ($cell !== null): ?>
                            <div class="form-check mt-1">
                                <input class="form-check-input" type="checkbox" id="<?php echo $idBase; ?>-remove"
                                       name="remove[<?php echo $shapeKey; ?>][<?php echo $modeKey; ?>]" value="1">
                                <label class="form-check-label small" for="<?php echo $idBase; ?>-remove">Remove this one</label>
                            </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
    </div>

    <div class="mt-3">
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i> Save logos</button>
        <span class="small text-muted ms-2">If any file is refused, nothing at all is saved.</span>
    </div>
</form>
<?php endif; ?>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
