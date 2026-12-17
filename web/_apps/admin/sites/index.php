<?php
// Path: public_html/admin/sites/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Organisations 🌐 (titled "Site Management" until #973)
 * -----------------------------------------------------------------------------
 * Lists all sites (active and inactive) for umbrella admins.
 * Provides create/edit forms and quick-glance site info cards.
 *
 * @package   Portal\App\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.9.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/45
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Countries;
use Portal\Core\OrganisationLogo;
use Portal\Core\ReservedKeys;
use Portal\Core\Site;

// 🛡️ Umbrella admin only
if (App::isUmbrellaAdmin() === false) {
    http_response_code(403);
    echo t('error.umbrella_admin_only');
    exit();
}

$db = App::db();

// 📋 Fetch all sites with user counts
$sites = Site::all($db);

// 📊 Get user counts per site
$userCounts = [];
$countResult = $db->query(
    'SELECT siteID, COUNT(*) AS cnt FROM tblUserSites WHERE isActive = 1 GROUP BY siteID'
);
if ($countResult !== false) {
    while ($row = $countResult->fetch_assoc()) {
        $userCounts[(int) $row['siteID']] = (int) $row['cnt'];
    }
}

// 🔒 #515 — which organisations (if any) carry a key that clashes with an
// address the portal relies on, keyed by siteID so the card loop below can
// look each one up with an O(1) isset() rather than scanning the list per
// card. A failure here must never stop this page rendering — it just means
// the badge is silently absent, same as "no clash" (#508's own lesson: an
// admin page must never crash part way through drawing itself).
$clashMap = [];
try {
    foreach (ReservedKeys::clashingSites($db) as $clash) {
        $clashMap[$clash['siteID']] = $clash;
    }
} catch (\Throwable) {
    $clashMap = [];
}

// 📋 Check for flash messages
$flashMsg  = $_SESSION['flash_msg'] ?? '';
$flashType = $_SESSION['flash_type'] ?? 'info';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

// 📝 What was typed into a save that was refused (see save.php). Shown once:
//    the box opens again by itself, filled in, with the reason inside it.
$keptForm = $_SESSION['sites_form_kept'] ?? null;
unset($_SESSION['sites_form_kept']);
if (is_array($keptForm) === false || $flashType !== 'danger') {
    $keptForm = null;
}

// The second logo box is offered only once its column exists (migration 331).
$darkLogoReady = isset($sites[0]) && array_key_exists('logoDarkPath', $sites[0]);

// 🖼️ Each organisation's logo as an address a browser can load, for the
//    preview in the box. An uploaded logo is stored as a file name.
$logoPreviews = [];
foreach ($sites as $previewSite) {
    $storedLogo = (string) ($previewSite['logoPath'] ?? '');
    $logoPreviews[(int) $previewSite['siteID']] = [
        'url'   => $storedLogo === Site::DEFAULT_LOGO_PATH ? null : OrganisationLogo::addressFor($storedLogo),
        'isSet' => $storedLogo !== '' && $storedLogo !== Site::DEFAULT_LOGO_PATH,
        'darkUrl'   => OrganisationLogo::addressFor((string) ($previewSite['logoDarkPath'] ?? '')),
        'darkIsSet' => (string) ($previewSite['logoDarkPath'] ?? '') !== '',
    ];
}
$oneOrganisation = Site::nameIsAlsoPortalName(1);
// The choice is offered only once its column exists (migration 329): before
// the upgrade has run there is nowhere to keep it.
$headerChoiceReady = isset($sites[0]) && array_key_exists('headerLogoOnly', $sites[0]);

// 🎨 Page setup
// #973: "Organisations", the name every sentence in the portal sends people to
// ("Admin, Organisations"). It was "Site Management" here and "Sites" in the
// menu, so somebody told to open Admin, Organisations found no such word.
$pageTitle   = 'Organisations';
$pageSection = 'admin';
$breadcrumbs = ['Admin' => Site::url('admin'), 'Organisations' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3 mb-0">
        <i class="fa-solid fa-sitemap me-2"></i> Organisations
    </h1>
    <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#siteModal"
            data-site-new>
        <i class="fa-solid fa-plus me-1"></i> New organisation
    </button>
</div>
<noscript>
    <div class="alert alert-warning">
        <i class="fa-solid fa-triangle-exclamation me-1"></i>
        <strong>JavaScript is disabled.</strong> The New organisation and Edit buttons need JavaScript to open their forms. Turn JavaScript on to add or change an organisation.
    </div>
</noscript>

<?php if ($flashMsg !== ''): ?>
<div class="alert alert-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?> alert-dismissible fade show" role="alert">
    <?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
</div>
<?php endif; ?>

<?php
// 🌐 #502 — how this installation tells its organisations apart, and the way
// to the page that changes it. Taken from Site, which holds what the portal
// worked out when this request started.
$setupLabel = Site::isMultisiteEnabled() === true
    ? (Site::MODE_LABELS[Site::detectionMode()] ?? Site::detectionMode())
    : 'One organisation only (multi-organisation is switched off)';
?>
<div class="alert alert-secondary d-flex flex-wrap align-items-center gap-2" role="note">
    <span class="me-auto">
        <i class="fa-solid fa-route me-1"></i>
        <strong>How organisations are told apart:</strong>
        <?php echo htmlspecialchars($setupLabel, ENT_QUOTES, 'UTF-8'); ?>
    </span>
    <a class="btn btn-sm btn-outline-primary" href="<?php echo htmlspecialchars(Site::url('admin/sites/setup'), ENT_QUOTES, 'UTF-8'); ?>">
        <i class="fa-solid fa-sliders me-1"></i> Change
    </a>
</div>

<?php
// 🚧 Before migration 217 has run, this page does not take a time zone
//    (#604): see admin/sites/save.php. It says so, with the way to the
//    upgrade, and each card shows the zone the portal is really using.
$zonesWait = Site::timezoneFacts()['inRow'] === false;
?>
<?php if ($zonesWait === true): ?>
<div class="alert alert-warning" role="alert" id="zones-wait-for-upgrade">
    <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
    <strong>Time zones cannot be chosen here yet.</strong>
    This installation has new files and has not yet run their database upgrade. Until it has, each organisation's time zone is still read from the old setting, and a zone chosen here would not be used.
    <a class="alert-link" href="<?php echo htmlspecialchars(Site::url('admin/upgrade'), ENT_QUOTES, 'UTF-8'); ?>">Run the upgrade first</a>, then choose time zones here.
</div>
<?php endif; ?>

<?php if (count($sites) === 0): ?>
<div class="alert alert-info">
    <i class="fa-solid fa-info-circle me-1"></i> No organisations yet.
</div>
<?php else: ?>
<div class="row g-3">
    <?php foreach ($sites as $site): ?>
    <?php
    $sId        = (int) $site['siteID'];
    $sName      = htmlspecialchars($site['siteName'], ENT_QUOTES, 'UTF-8');
    $sKey       = htmlspecialchars($site['siteKey'], ENT_QUOTES, 'UTF-8');
    $sHost      = htmlspecialchars($site['hostPattern'] ?? '—', ENT_QUOTES, 'UTF-8');
    $sColor     = htmlspecialchars($site['primaryColor'] ?? '#0d6efd', ENT_QUOTES, 'UTF-8');
    $sCopyright = Site::isCopyrightPlaceholder((string) ($site['copyrightOrg'] ?? '')) === true
        ? 'The organisation\'s name'
        : htmlspecialchars((string) $site['copyrightOrg'], ENT_QUOTES, 'UTF-8');
    // 🕰️ The zone exactly as stored, and whether it is a zone name (#604).
    //    Site::timezone() answers UTC for stored text that is not one, so the
    //    card says so instead of showing text the portal is not using.
    //    Before migration 217 has run the row is not what the portal uses, so
    //    the card shows the zone it IS using and no warning about the row.
    $sTzStored  = $zonesWait === true ? Site::timezone($sId) : (string) ($site['timezone'] ?? '');
    $sTzKnown   = Site::isZoneName($sTzStored);
    $sTzInDoubt = $sTzKnown === false && Site::phpCanOpenZone($sTzStored) === true;
    $sTz        = htmlspecialchars($sTzStored, ENT_QUOTES, 'UTF-8');
    $sActive    = ((string) $site['isActive'] === '1');
    $sUsers     = $userCounts[$sId] ?? 0;
    ?>
    <div class="col-md-6 col-xl-4">
        <div class="card h-100<?php echo ($sActive === false) ? ' border-secondary opacity-75' : ''; ?>">
            <div class="card-header d-flex align-items-center gap-2" style="border-left: 4px solid <?php echo $sColor; ?>">
                <strong><?php echo $sName; ?></strong>
                <?php if ($sActive === false): ?>
                <span class="badge bg-secondary ms-auto">Inactive</span>
                <?php else: ?>
                <span class="badge bg-success ms-auto">Active</span>
                <?php endif; ?>
                <?php if (isset($clashMap[$sId])): ?>
                <!-- 🔒 #515 — this organisation's key is the same as an address the portal itself relies on. -->
                <span class="badge bg-warning text-dark">Key is reserved</span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <dl class="row mb-0 small">
                    <dt class="col-5">Key</dt>
                    <dd class="col-7">
                        <code><?php echo $sKey; ?></code>
                        <?php if (isset($clashMap[$sId])): ?>
                        <div class="small text-warning-emphasis">
                            <?php echo htmlspecialchars(
                                ReservedKeys::describe($clashMap[$sId]['siteKey'], $clashMap[$sId]['kinds']),
                                ENT_QUOTES,
                                'UTF-8'
                            ); ?>
                        </div>
                        <?php endif; ?>
                    </dd>

                    <dt class="col-5">Own address</dt>
                    <dd class="col-7"><?php echo $sHost; ?></dd>

                    <dt class="col-5">Time zone</dt>
                    <dd class="col-7">
                        <?php if ($sTzKnown === true): ?>
                            <?php echo $sTz; ?>
                        <?php else: ?>
                            <span class="text-danger" data-zone-problem="<?php echo $sTzInDoubt === true ? 'in-doubt' : 'unknown'; ?>">
                                <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                                <?php echo $sTzStored === '' ? 'None chosen' : 'Stored as "' . $sTz . '", which is not a time zone name the portal knows'; ?>.
                                UTC is used. Choose the right one with Edit.
                                <?php if ($sTzInDoubt === true): ?>
                                    Until then, outside calendars with no time zone of their own are not imported for this organisation.
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                    </dd>

                    <dt class="col-5">Copyright</dt>
                    <dd class="col-7"><?php echo $sCopyright; ?></dd>

                    <dt class="col-5">Users</dt>
                    <dd class="col-7">
                        <a href="<?php echo htmlspecialchars(Site::url('admin/sites/users'), ENT_QUOTES, 'UTF-8'); ?>?site=<?php echo $sId; ?>"><?php echo $sUsers; ?> user<?php echo ($sUsers !== 1) ? 's' : ''; ?></a>
                    </dd>
                </dl>
            </div>
            <div class="card-footer d-flex gap-2">
                <button type="button" class="btn btn-sm btn-outline-primary"
                        data-bs-toggle="modal" data-bs-target="#siteModal"
                        data-site-edit="<?php echo htmlspecialchars(json_encode($site, JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>">
                    <i class="fa-solid fa-pen me-1"></i> Edit
                </button>
                <a href="<?php echo htmlspecialchars(Site::url('admin/sites/users'), ENT_QUOTES, 'UTF-8'); ?>?site=<?php echo $sId; ?>" class="btn btn-sm btn-outline-secondary">
                    <i class="fa-solid fa-users me-1"></i> Users
                </a>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- 📝 New / Edit organisation box (the "New Site" / "Edit Site" box until #973) -->
<div class="modal fade" id="siteModal" tabindex="-1" aria-labelledby="siteModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-fullscreen-sm-down">
        <form method="post" enctype="multipart/form-data" action="<?php echo htmlspecialchars(Site::url('admin/sites/save'), ENT_QUOTES, 'UTF-8'); ?>" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="siteID" id="formSiteID" value="">

            <div class="modal-header">
                <h5 class="modal-title" id="siteModalLabel">
                    <i class="fa-solid fa-sitemap me-1"></i> <span id="modalTitleText">New organisation</span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body">
                <?php if ($keptForm !== null): ?>
                <div class="alert alert-danger" role="alert" id="formRefusal">
                    <?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?>
                    What you typed is still here. If you had chosen a logo file, choose it again.
                </div>
                <?php endif; ?>
                <div class="mb-3">
                    <label for="formSiteName" class="form-label">Organisation name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="formSiteName" name="siteName" required maxlength="255">
                    <?php if ($oneOrganisation === true): ?>
                    <div class="form-text d-none" id="formSiteNameAlso">This is also your portal's name, for example on the sign-in page and in e-mails. Changing it here changes both, so you only type it once.</div>
                    <?php endif; ?>
                </div>
                <div class="mb-3">
                    <label for="formSiteKey" class="form-label">Organisation key <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="formSiteKey" name="siteKey" required maxlength="50"
                           pattern="[a-z0-9\-]+" title="Lowercase letters, numbers, and hyphens only">
                    <div class="form-text">Machine-readable slug (e.g. <code>cambridge</code>, <code>leeds</code>)</div>
                </div>
                <div class="mb-3">
                    <label for="formHostPattern" class="form-label">Own address</label>
                    <input type="text" class="form-control" id="formHostPattern" name="hostPattern" maxlength="253"
                           autocapitalize="none" spellcheck="false">
                    <div class="form-text">Only used when each organisation has an address of its own. A plain host name, with no
                        <code>https://</code> and no <code>/</code>. Example: <code>cambridge.portal.example.org</code>. No two
                        organisations may share one.</div>
                </div>
                <div class="mb-3">
                    <label for="formLogoFile" class="form-label">Logo</label>
                    <div class="mb-2 d-none" id="formLogoPreviewWrap">
                        <img id="formLogoPreview" alt="The logo in use now" class="border rounded p-1 bg-white" style="max-height:64px;max-width:100%;">
                    </div>
                    <input type="file" class="form-control" id="formLogoFile" name="logoFile"
                           accept="image/png,image/jpeg,image/webp,.png,.jpg,.jpeg,.webp" aria-describedby="formLogoFileHelp">
                    <div class="form-text" id="formLogoFileHelp">A PNG, JPEG or WebP picture, 2 MB at most. It is shown on the sign-in page and at the top of every page. Leave this empty to keep the logo as it is.</div>
                    <div class="form-check mt-2 d-none" id="formStandardLogoWrap">
                        <input class="form-check-input" type="checkbox" id="formStandardLogo" name="useStandardLogo" value="1">
                        <label class="form-check-label" for="formStandardLogo">Use the standard logo</label>
                    </div>
                </div>
                <?php if ($darkLogoReady === true): ?>
                <div class="mb-3">
                    <label for="formLogoDarkFile" class="form-label">Logo for dark backgrounds (optional)</label>
                    <div class="mb-2 d-none" id="formLogoDarkPreviewWrap">
                        <img id="formLogoDarkPreview" alt="The logo in use now in dark mode" class="border rounded p-1 bg-dark" style="max-height:64px;max-width:100%;">
                    </div>
                    <input type="file" class="form-control" id="formLogoDarkFile" name="logoDarkFile"
                           accept="image/png,image/jpeg,image/webp,.png,.jpg,.jpeg,.webp" aria-describedby="formLogoDarkFileHelp">
                    <div class="form-text" id="formLogoDarkFileHelp">The same logo with light lettering, shown instead when somebody uses dark mode. Same kinds of picture, 2 MB at most. With none, your logo is shown on a light patch in dark mode so that it can still be read. It is only used when a logo is uploaded above.</div>
                    <div class="form-check mt-2 d-none" id="formRemoveDarkLogoWrap">
                        <input class="form-check-input" type="checkbox" id="formRemoveDarkLogo" name="removeDarkLogo" value="1">
                        <label class="form-check-label" for="formRemoveDarkLogo">Remove the logo for dark backgrounds</label>
                    </div>
                </div>
                <?php endif; ?>
                <?php if ($headerChoiceReady === true): ?>
                <div class="mb-3">
                    <label for="formHeaderBrand" class="form-label">At the top of every page, show</label>
                    <select class="form-select" id="formHeaderBrand" name="headerBrand" aria-describedby="formHeaderBrandHelp">
                        <option value="both">Logo and name</option>
                        <option value="logo">Logo only</option>
                    </select>
                    <div class="form-text" id="formHeaderBrandHelp">"Logo only" suits a logo that already has the name in it. The name is still read out to people who use a screen reader. If no logo of your own is uploaded, or the logo cannot be loaded, the name is shown as usual.</div>
                </div>
                <?php endif; ?>
                <div class="mb-3">
                    <label for="formPrimaryColor" class="form-label">Primary Colour</label>
                    <input type="color" class="form-control form-control-color" id="formPrimaryColor"
                           name="primaryColor" value="#5e6ad2" aria-describedby="formPrimaryColorHelp">
                    <div class="form-text" id="formPrimaryColorHelp">Any colour works in light and dark mode: the portal picks white or dark words to go on it, and, where the colour itself is used for words or links, uses a darker or lighter shade of it if that is what it takes for them to be read. (Not adjusted: the coloured times on calendar events, and most marks drawn on the colour, such as the tick in a ticked box.)</div>
                </div>
                <div class="mb-3">
                    <label for="formCopyrightOrg" class="form-label">Copyright Organisation</label>
                    <input type="text" class="form-control" id="formCopyrightOrg" name="copyrightOrg" maxlength="255" aria-describedby="formCopyrightOrgHelp">
                    <div class="form-text" id="formCopyrightOrgHelp">The name in the copyright line at the foot of every page. Leave this empty to use the organisation's name, including after you rename it.</div>
                </div>
                <div class="mb-3">
                    <label for="formTimezone" class="form-label">Time zone</label>
                    <?php
                    // 🕰️ A list of real zone names (Site::zoneNames(), the list
                    //    Site::isZoneName() tests against). The first, empty
                    //    choice is what shows for an organisation whose stored
                    //    zone is not on the list: the box is required, so a
                    //    zone has to be CHOSEN before anything can be saved,
                    //    and the save handler refuses an empty one too. It
                    //    used to show nothing selected and save "UTC".
                    ?>
                    <select class="form-select" id="formTimezone" name="timezone" <?php echo $zonesWait === true ? 'disabled' : 'required'; ?>>
                        <option value="">Choose a time zone…</option>
                        <?php
                        $tzList = Site::zoneNames();
                        foreach ($tzList as $tz) {
                            echo '<option value="' . htmlspecialchars($tz, ENT_QUOTES, 'UTF-8') . '">'
                                . htmlspecialchars($tz, ENT_QUOTES, 'UTF-8') . '</option>';
                        }
                        ?>
                    </select>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="formIsActive" name="isActive" value="1" checked>
                    <label class="form-check-label" for="formIsActive">Active</label>
                </div>
                <details>
                    <summary>Advanced</summary>
                    <div class="mt-2">
                        <label for="formFaviconPath" class="form-label">Favicon Path</label>
                        <input type="text" class="form-control" id="formFaviconPath" name="faviconPath" maxlength="500"
                               placeholder="/assets/images/favicon.ico">
                        <div class="form-text">The small icon a browser shows on the tab. A URL or path to it. Leave blank to use the default.</div>
                    </div>
                </details>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-floppy-disk me-1"></i> Save
                </button>
            </div>
        </form>
    </div>
</div>

<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
// 🕰️ A NEW organisation's time zone is pre-selected from the installation's
//    country (#942, D-133): a new organisation follows the installation's
//    country until it chooses its own, and the zone follows the country. It
//    used to start on UTC for every customer anywhere.
//
//    The zones of the installation's country come from PHP's own zone data
//    (Countries::zonesOf()). Of those: the zone of the browser in front of the
//    page when it is one of them (somebody in New York setting up a United
//    States installation gets New York, not the first zone alphabetically,
//    which is Adak); else the country's only zone when it has exactly one;
//    else nothing, and the box asks. Nothing is looked up or sent anywhere:
//    the browser's zone is read in the browser. Only a suggestion: the box
//    can be changed, and an EDITED organisation keeps the zone it has.
var installationCountryZones = <?php echo json_encode(Countries::zonesOf(Countries::ofInstallation()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
function suggestedZone() {
    var browserZone = '';
    try {
        browserZone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
    } catch (e) {
        browserZone = '';
    }
    if (installationCountryZones.indexOf(browserZone) !== -1) { return browserZone; }
    if (installationCountryZones.length === 1) { return installationCountryZones[0]; }
    return '';
}

// 🖼️ Each organisation's current logo, for the preview. Filled by PHP, because
//    an uploaded logo's address is worked out on the server.
var logoPreviews = <?php echo json_encode((object) $logoPreviews, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
function showLogoFor(siteID) {
    var info = logoPreviews[siteID] || { url: null, isSet: false };
    var img = document.getElementById('formLogoPreview');
    if (info.url) { img.setAttribute('src', info.url); } else { img.removeAttribute('src'); }
    document.getElementById('formLogoPreviewWrap').classList.toggle('d-none', !info.url);
    document.getElementById('formStandardLogoWrap').classList.toggle('d-none', !info.isSet);
    document.getElementById('formLogoFile').value = '';
    document.getElementById('formStandardLogo').checked = false;
    if (document.getElementById('formLogoDarkFile')) {
        var darkImg = document.getElementById('formLogoDarkPreview');
        if (info.darkUrl) { darkImg.setAttribute('src', info.darkUrl); } else { darkImg.removeAttribute('src'); }
        document.getElementById('formLogoDarkPreviewWrap').classList.toggle('d-none', !info.darkUrl);
        document.getElementById('formRemoveDarkLogoWrap').classList.toggle('d-none', !info.darkIsSet);
        document.getElementById('formLogoDarkFile').value = '';
        document.getElementById('formRemoveDarkLogo').checked = false;
    }
    var also = document.getElementById('formSiteNameAlso');
    if (also) { also.classList.toggle('d-none', String(siteID) !== '1'); }
}

function setHeaderBrand(value) {
    var box = document.getElementById('formHeaderBrand');
    if (box) { box.value = value === 'logo' ? 'logo' : 'both'; }
}

function resetSiteForm() {
    setHeaderBrand('both');
    document.getElementById('formSiteID').value = '';
    document.getElementById('formSiteName').value = '';
    document.getElementById('formSiteKey').value = '';
    document.getElementById('formHostPattern').value = '';
    showLogoFor('');
    document.getElementById('formFaviconPath').value = '';
    document.getElementById('formPrimaryColor').value = '#5e6ad2';
    document.getElementById('formCopyrightOrg').value = '';
    document.getElementById('formTimezone').value = suggestedZone();
    if (document.getElementById('formTimezone').selectedIndex < 0) {
        document.getElementById('formTimezone').value = '';
    }
    document.getElementById('formIsActive').checked = true;
    document.getElementById('modalTitleText').textContent = 'New organisation';
}

function editSite(site) {
    document.getElementById('formSiteID').value = site.siteID || '';
    document.getElementById('formSiteName').value = site.siteName || '';
    document.getElementById('formSiteKey').value = site.siteKey || '';
    document.getElementById('formHostPattern').value = site.hostPattern || '';
    showLogoFor(site.siteID || '');
    // A stored row has headerLogoOnly; a form kept after a refusal has headerBrand.
    setHeaderBrand(site.headerBrand || (String(site.headerLogoOnly) === '1' ? 'logo' : 'both'));
    document.getElementById('formFaviconPath').value = site.faviconPath || '';
    document.getElementById('formPrimaryColor').value = site.primaryColor || '#5e6ad2';
    document.getElementById('formCopyrightOrg').value = site.copyrightOrg || '';
    // The stored zone; when it is not on the list this leaves the box on
    // "Choose a time zone…", which has to be answered before saving (#604).
    document.getElementById('formTimezone').value = site.timezone || '';
    if (document.getElementById('formTimezone').selectedIndex < 0) {
        document.getElementById('formTimezone').value = '';
    }
    document.getElementById('formIsActive').checked = (String(site.isActive) === '1');
    document.getElementById('modalTitleText').textContent = 'Edit organisation';
}

// 👂 "New organisation" (was "New Site", #973) and each "Edit" button fill the box through the two functions
// above. They used to call them with onclick="..." written on the button,
// which browsers refuse on a page with the standard header (#144, 3 June 2026;
// #625). The box still opened (Bootstrap opens it from data-bs-toggle), but
// nothing filled it: "Edit" opened as an empty "New organisation", so retyping and
// saving would have made a SECOND site.
//
// It is now done the way the other Edit boxes do it (Departments, Groups,
// Users): the box says it is about to open, and names the button that opened
// it. "New organisation" carries data-site-new. Each "Edit" carries the site's details
// in data-site-edit, as the same JSON with the same escaping that used to be
// printed into the handler. They are read here as data and never run as script.
document.getElementById('siteModal').addEventListener('show.bs.modal', function (event) {
    var btn = event.relatedTarget;
    if (!btn || typeof btn.hasAttribute !== 'function') { return; }
    if (btn.hasAttribute('data-site-new') === true) {
        resetSiteForm();
        return;
    }
    if (btn.hasAttribute('data-site-edit') === true) {
        var site = null;
        try { site = JSON.parse(btn.getAttribute('data-site-edit')); } catch (e) { site = null; }
        // A site whose details cannot be read must NOT open as a form: an
        // empty form here is a "New organisation" form, and saving it would make a
        // second site. So the box is stopped from opening instead.
        if (site === null || typeof site !== 'object') { event.preventDefault(); return; }
        editSite(site);
    }
});
<?php if ($keptForm !== null): ?>
// 📝 A save was refused: open the box again with what was typed. Bootstrap is
//    loaded by the footer, below this script, so this waits for it.
document.addEventListener('DOMContentLoaded', function () {
    var kept = <?php echo json_encode($keptForm, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
    if (kept.siteID === '' || kept.siteID === '0') { kept.siteID = ''; }
    editSite(kept);
    if (kept.siteID === '') {
        document.getElementById('modalTitleText').textContent = 'New organisation';
    }
    if (window.bootstrap && window.bootstrap.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(document.getElementById('siteModal')).show();
    }
});
<?php endif; ?>
</script>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
