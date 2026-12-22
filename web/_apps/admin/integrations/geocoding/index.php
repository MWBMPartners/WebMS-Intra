<?php
// Path: _apps/admin/integrations/geocoding/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Geocoding integration settings 🌍 (#456 Chunk A)
 * -----------------------------------------------------------------------------
 * Provider chain: Google (when a key is set) -> OpenStreetMap Nominatim
 * fallback (the portal waits about a second between its own calls, cached, attribution required). Nominatim
 * requires a descriptive User-Agent built from the product name/version +
 * an admin contact address (`privacy.contactEmail`, falling back to
 * `mail.defaultFromAddress`).
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.5.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/456
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/943
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\InstallationSettings;
use Portal\Core\OsKey;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

// 🏢 THE INSTALLATION'S OWN ROWS, never the merged settings (#943, #674). save.php
//    writes both of these installation-wide (`siteID IS NULL`), so the box and the
//    "configured" badge must show THAT row. WHAT WAS WRONG: they were read from the
//    merged settings, where the open organisation's own row has already won, so a
//    global administrator who opened this page inside such an organisation saw ITS
//    switch, pressed Save without touching anything, and made it every organisation's.
$hasGoogleKey = ((string) (InstallationSettings::value('geo.google.apiKey') ?? '')) !== '';
$autoGeocode  = (string) (InstallationSettings::value('geo.autoGeocode') ?? 'false') === 'true';
$addressSuggest = (string) (InstallationSettings::value('geo.addressSuggest') ?? 'true') === 'true';
// 🔎 Said on the page when this organisation uses something else (names only).
$installWideDiffering = InstallationSettings::differsHere('geo');
// 📮 The contact Nominatim is told is the EFFECTIVE one for this organisation:
//    it is what the lookup really sends, and this page does not save it.
$contactEmail = (string) (App::settings('privacy.contactEmail') ?? '');
if ($contactEmail === '') {
    $contactEmail = (string) (App::settings('mail.defaultFromAddress') ?? '');
}

// 📊 Cache stats — read-only, prepared statement.
$cacheCount = 0;
$cacheLastUsed = null;
$db = App::db();
$statsStmt = $db->prepare('SELECT COUNT(*) AS c, MAX(lastUsedAt) AS lastUsed FROM tblGeocodeCache');
if ($statsStmt !== false) {
    $statsStmt->execute();
    $row = $statsStmt->get_result()->fetch_assoc();
    $statsStmt->close();
    $cacheCount = (int) ($row['c'] ?? 0);
    $cacheLastUsed = $row['lastUsed'] ?? null;
}


// 🗝️ The Ordnance Survey key (D-290): WHAT each level holds, never the key itself.
//    An organisation's own administrator manages its own key; the installation's
//    is for a global administrator. See OsKey for why no box is ever filled in.
$osStatus      = OsKey::status($db, Site::id());
$osIsRootAdmin = App::isRootAdmin() === true;

$csrf = htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8');

$pageTitle   = 'Geocoding Integration';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Geocoding' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-earth-europe me-2"></i>Geocoding Integration</h1>
<p class="text-secondary">
    Finds the map position (coordinates) for an address. When a key is set below, <strong>Google</strong>
    is asked first; if it has no answer, or its answer is not a usable map position, <strong>OpenStreetMap
    Nominatim</strong> is asked instead. With no key, only Nominatim is asked. The portal waits about a
    second between its own calls to Nominatim, as its rules ask, but two look-ups made at the same
    moment are not held apart.
    A usable answer is kept, so the same address limited to the same country is normally looked up
    only once; an address that got no usable answer is asked again the next time.
</p>
<?php
// 📝 #1034 (12 November 2026): this used to say "Google when a key is set,
//    otherwise Nominatim" and "a given address is only ever geocoded once".
//    Neither was true: a failed or unusable Google answer falls through to
//    Nominatim, an answer that is not a real position is never kept (so it is
//    asked again), and since #1035 the same address is kept once per country.
//    Round 3 (12 November 2026) removed two more untrue claims: "(and back)" —
//    nothing turns coordinates into an address, `Geocoder::reverse()` has
//    never had a caller (`git log -S"Geocoder::reverse" e3f8cbc1 -- web/` shows only
//    3694c693; 44970579 adds the name only in comments) — and "at most once a
//    second", which the spacing cannot
//    guarantee because nothing locks it (see Geocoder::throttle()).
?>

<div class="alert alert-info small">
    Nominatim's usage policy requires a descriptive User-Agent identifying this install and an admin
    contact. That contact currently resolves to
    <code><?php echo $contactEmail !== '' ? htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8') : 'not set'; ?></code>
    (<a href="<?php echo htmlspecialchars(Site::url('admin/settings'), ENT_QUOTES, 'UTF-8'); ?>">Privacy contact e-mail</a>, falling back to <?php echo \Portal\Core\SettingLabels::mention('mail.defaultFromAddress'); ?>).
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'install-wide-notice.php'; ?>

<div class="card mb-4">
    <div class="card-header"><strong>Provider</strong></div>
    <div class="card-body">
        <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/integrations/geocoding/save'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-3">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">

            <div class="col-md-6">
                <label class="form-label">Google Geocoding API key <?php echo $hasGoogleKey === true ? '<span class="badge bg-success">configured</span>' : '<span class="badge bg-secondary">not set</span>'; ?></label>
                <input type="password" name="googleApiKey" class="form-control" autocomplete="off"
                       placeholder="<?php echo $hasGoogleKey === true ? 'Leave blank to keep current' : 'Optional — blank uses Nominatim only'; ?>">
                <small class="text-muted">Never re-displayed once saved.</small>
            </div>

            <div class="col-12">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="geoAuto" name="autoGeocode" value="1" <?php echo $autoGeocode === true ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="geoAuto">
                        Automatically look up coordinates when a venue/event address is saved without coordinates
                    </label>
                    <div class="form-text">Best-effort — a failed or slow geocode never blocks the save. The manual "Look up coordinates" button always works regardless of this setting.</div>
                </div>
            </div>

            <div class="col-12">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="geoSuggest" name="addressSuggest" value="1" <?php echo $addressSuggest === true ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="geoSuggest">
                        Suggest addresses while people type
                    </label>
                    <div class="form-text">On unless you untick it. While somebody types an address, what they have typed so far is sent to an outside company (Photon, which uses OpenStreetMap data) so it can offer matching addresses. Nothing typed is stored by the portal. This applies to every organisation on this installation.</div>
                </div>
            </div>

            <div class="col-12">
                <button class="btn btn-primary" type="submit">Save settings</button>
            </div>
        </form>

        <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/integrations/geocoding/test'), ENT_QUOTES, 'UTF-8'); ?>" class="mt-3 pt-3 border-top">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <button class="btn btn-outline-secondary" type="submit">
                <i class="fa-solid fa-plug me-1"></i>Test connection
            </button>
            <small class="text-muted d-block mt-1">Looks up a fixed test address with the providers themselves (never a kept answer) and says which one answered.</small>
        </form>
    </div>
</div>

<div class="card mb-4" id="os-key">
    <div class="card-header"><strong>Ordnance Survey key</strong></div>
    <div class="card-body">
        <p class="text-secondary small">
            Ordnance Survey (the national mapping agency) gives out keys for its services. The portal keeps a
            key here, sealed and never shown again, for the two Ordnance Survey services on the
            <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/uk-services'), ENT_QUOTES, 'UTF-8'); ?>">UK government services</a>
            page, which find which nation a postcode is in. <strong>Nothing is sent to Ordnance Survey unless an
            administrator has switched one of those services on there</strong>, and then only the postcode, and
            only when somebody presses a button for it (the test button uses a fixed example postcode). Storing a
            key is optional. This page does not check the key with Ordnance Survey, so it cannot say that a
            stored key works.
        </p>
        <?php
        // 🧾 One sentence for what is in force here, from OsKey::status() alone.
        $osWords = [
            OsKey::WHOSE_OWN          => 'This organisation&rsquo;s own key is stored. It is used only by the Ordnance Survey services, and only when one is switched on for this organisation.',
            OsKey::WHOSE_INSTALLATION => 'This organisation has no key of its own; the installation&rsquo;s key is stored. It is used only by the Ordnance Survey services, and only when one is switched on for this organisation.',
            OsKey::WHOSE_NONE         => 'No key is set, here or for the installation.',
            OsKey::WHOSE_PROBLEM      => 'This organisation&rsquo;s own key is stored but cannot be read (the portal&rsquo;s secret-key file may have been replaced). It is not replaced by the installation&rsquo;s key. Save it again, or remove it.',
        ];
        ?>
        <p class="mb-3" data-os-key-state="<?php echo htmlspecialchars($osStatus['whose'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo $osWords[$osStatus['whose']]; ?></p>

        <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/integrations/geocoding/save'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-3 mb-3">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="osLevel" value="own">
            <div class="col-md-8">
                <label class="form-label" for="osKeyOwn">This organisation&rsquo;s own key
                    <?php echo $osStatus['own'] === OsKey::STORED ? '<span class="badge bg-success">a key is stored</span>' : ($osStatus['own'] === OsKey::UNREADABLE ? '<span class="badge bg-warning text-dark">stored, cannot be read</span>' : '<span class="badge bg-secondary">not set</span>'); ?></label>
                <input type="password" id="osKeyOwn" name="osKey" class="form-control" autocomplete="off" maxlength="<?php echo (int) OsKey::MAX_LENGTH; ?>"
                       placeholder="<?php echo $osStatus['own'] === OsKey::NOT_SET ? 'Optional' : 'Leave blank to keep the stored key'; ?>">
                <small class="text-muted">Never shown again once saved. Leaving the box blank changes nothing.</small>
            </div>
            <div class="col-12">
                <button class="btn btn-primary" type="submit" name="osAction" value="save">Save this organisation&rsquo;s key</button>
                <?php if ($osStatus['own'] !== OsKey::NOT_SET): ?>
                    <button class="btn btn-outline-danger" type="submit" name="osAction" value="remove">Remove this organisation&rsquo;s key</button>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($osIsRootAdmin === true): ?>
            <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/integrations/geocoding/save'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-3 pt-3 border-top">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <input type="hidden" name="osLevel" value="installation">
                <div class="col-md-8">
                    <label class="form-label" for="osKeyInstall">The installation&rsquo;s key, for every organisation without its own
                        <?php echo $osStatus['installation'] === OsKey::STORED ? '<span class="badge bg-success">a key is stored</span>' : ($osStatus['installation'] === OsKey::UNREADABLE ? '<span class="badge bg-warning text-dark">stored, cannot be read</span>' : '<span class="badge bg-secondary">not set</span>'); ?></label>
                    <input type="password" id="osKeyInstall" name="osKey" class="form-control" autocomplete="off" maxlength="<?php echo (int) OsKey::MAX_LENGTH; ?>"
                           placeholder="<?php echo $osStatus['installation'] === OsKey::NOT_SET ? 'Optional' : 'Leave blank to keep the stored key'; ?>">
                    <small class="text-muted">Ordnance Survey may charge whoever holds a key for what it is used for. Its paid look-up service uses an organisation&rsquo;s own key only, unless you choose to share this one on the UK government services page.</small>
                </div>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit" name="osAction" value="save">Save the installation&rsquo;s key</button>
                    <?php if ($osStatus['installation'] !== OsKey::NOT_SET): ?>
                        <button class="btn btn-outline-danger" type="submit" name="osAction" value="remove">Remove the installation&rsquo;s key</button>
                    <?php endif; ?>
                </div>
            </form>
        <?php else: ?>
            <p class="small text-muted mb-0">The installation&rsquo;s key is set by a global administrator.</p>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Cache</strong></div>
    <div class="card-body">
        <div class="portal-data-list">
            <div class="portal-data-row">
                <div class="col-6 fw-semibold">Cached results</div>
                <div class="col-6"><?php echo (int) $cacheCount; ?></div>
            </div>
            <div class="portal-data-row">
                <div class="col-6 fw-semibold">Last used</div>
                <div class="col-6"><?php echo $cacheLastUsed !== null ? htmlspecialchars((string) $cacheLastUsed, ENT_QUOTES, 'UTF-8') : '—'; ?></div>
            </div>
        </div>
    </div>
</div>

<a href="<?php echo htmlspecialchars(Site::url('admin/integrations'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-arrow-left me-1"></i>Integrations</a>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
