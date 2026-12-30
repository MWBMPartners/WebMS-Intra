<?php
// Path: _apps/admin/settings/organisation/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Organisation / Site HQ address 🏠 (#456 Chunk A)
 * -----------------------------------------------------------------------------
 * The site-wide "where is this organisation" address — feeds public pages
 * / feeds / branding that need a physical HQ location. Stored as nine
 * global (`siteID IS NULL`) `org.*` settings keys (the `portal.sabbath.
 * location_lat/lng` precedent) rather than a `tblSites` column, so a
 * multi-site install gets free per-site overrides via the existing
 * `App::settingForSite()` pattern if ever needed later.
 *
 * THE "WEB ADDRESSES" CARD (#500) is the second form on this page: the
 * portal's own web address (the `site.url` setting, read and judged only by
 * Portal\Core\PortalAddress), which is for the whole installation and which
 * only a global administrator may change, and this organisation's own
 * support e-mail address, which any of its administrators may change (#677).
 *
 * A global administrator is also shown the SHARED support e-mail address
 * (#684): the installation's row, used by every organisation that has not set
 * its own. Its box is filled from InstallationSettings::layer(), never from
 * the merged settings, and is not drawn for anybody else.
 *
 * THE "WHOLE INSTALLATION" CARD (#967, #991) is drawn only for a global
 * administrator: the installation's OWN country and currency, which every
 * organisation that chose "Same as the installation" follows. Before it, no
 * checked page could change either after installation. Its boxes are filled
 * from the installation's own rows, never the merged settings (#674), and
 * carry the value they were drawn with so an older tab saved untouched writes
 * nothing (#875's shape). The general Settings editor refuses both keys.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.4.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/456
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\InstallationSettings;
use Portal\Core\Auth;
use Portal\Core\Countries;
use Portal\Core\Currency;
use Portal\Core\PortalAddress;
use Portal\Core\Router;
use Portal\Core\Site;

require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-input.php';
require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-display.php';
require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-map-assets.php';

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$values = [
    'line1'       => (string) (App::settings('org.address.line1') ?? ''),
    'line2'       => (string) (App::settings('org.address.line2') ?? ''),
    'city'        => (string) (App::settings('org.address.city') ?? ''),
    'region'      => (string) (App::settings('org.address.region') ?? ''),
    'postcode'    => (string) (App::settings('org.address.postcode') ?? ''),
    // 🌍 The country this organisation IS in (its own, else the installation's),
    //    for the preview below only. The country BOX is drawn separately and
    //    reads the organisation's OWN row: see $countryOwn.
    'countryCode' => Countries::ofOrganisation(Site::id()),
    'lat'         => (string) (App::settings('org.latitude') ?? ''),
    'lng'         => (string) (App::settings('org.longitude') ?? ''),
    'w3w'         => (string) (App::settings('org.what3words') ?? ''),
];
$hasCoords = $values['lat'] !== '' && $values['lng'] !== '';

// 🌍 THE COUNTRY BOX (#942, D-133). Each organisation chooses its own country,
//    starting from the installation's (which the installer asked for).
//
//    The box shows ONLY this organisation's own choice, never the merged
//    value, for the reason the support e-mail box below gives (#674, #677):
//    the merged value is the installation's where the organisation has none,
//    and a Save would then copy it into the organisation's own row, so a later
//    change to the installation's country would reach this organisation never
//    again. "Same as the installation" is the first choice and is what an
//    organisation that has not chosen sees selected.
//
//    It used to show the merged value, or 'GB' when there was none, for every
//    customer anywhere — so pressing Save made the organisation British.
$countryOwn          = Countries::ownOf(Site::id());
$countryInstallation = Countries::ofInstallation();
$countryChoices      = Countries::choices();
// What the organisation's own row HOLDS. Usually the same as $countryOwn; it
// differs only for text that is not two capital letters (say "GBR", typed into
// the general Settings editor), which counts as "not chosen" everywhere and so
// the installation's country is in force.
$countryOwnText      = Countries::ownStoredText(Site::id());
$countryOwnUnusable  = $countryOwnText !== '' && $countryOwn === '';
// Text the organisation holds that is not on the list is offered as a choice
// too, and selected. Without it NO option would carry `selected`, or the wrong
// one would, and a select with none selected is a vote for the first option
// (#763) — here "Same as the installation", so the next Save would quietly
// delete the organisation's own row with nobody told. The save handler accepts
// the stored text back unchanged, so the rest of the address can still be saved.
$countrySelected     = $countryOwnText !== '' ? $countryOwnText : '';
if ($countrySelected !== '' && isset($countryChoices[$countrySelected]) === false) {
    $countryChoices = [$countrySelected => $countrySelected . ' (not on the portal\'s list)'] + $countryChoices;
}
$countryInForce = $countryOwn !== '' ? $countryOwn : $countryInstallation;

// 🕰️ A value that follows from the country: the organisation's TIME ZONE
//    (D-133: pre-selected from the country, never forced). It is kept on the
//    organisation's own row and changed at Admin, Organisations (#604), so
//    this page does not change it: it says when the two do not agree, and
//    which zone the country would suggest, and leaves the decision to whoever
//    sets the zone.
$zoneNow       = Site::timezone(Site::id());
$zoneCountry   = Countries::ofZone($zoneNow);
$zoneSuggested = $countryInForce !== '' ? Countries::onlyZone($countryInForce) : '';
$zoneAdvice    = '';
if ($countryInForce !== '' && $zoneCountry !== $countryInForce
    && in_array($zoneNow, Countries::zonesOf($countryInForce), true) === false
) {
    $zoneAdvice = 'This organisation\'s time zone is ' . $zoneNow . ', which is not in '
        . Countries::name($countryInForce) . '.'
        . ($zoneSuggested !== '' ? ' ' . Countries::name($countryInForce) . ' uses ' . $zoneSuggested . '.' : '')
        . ' If the time zone is wrong, ' . (App::isUmbrellaAdmin() === true ? 'change it' : 'ask a global administrator to change it')
        . ' at Admin, Organisations; times on every page follow it.';
}

// 💷 THE CURRENCY BOX (#966, D-133). One currency per organisation: its own
//    when it has chosen one, else the installation's, else none (amounts are
//    then plain numbers, never pounds).
//
//    The box shows the organisation's OWN row (#674): showing the currency in
//    force would copy the installation's into this organisation's own row on
//    a Save that touched nothing. It is pre-selected from the country (D-133)
//    ONLY when no currency is in force at all — the setting-up case.
//    Otherwise the page ADVISES when the currency and the country disagree,
//    as it does for the time zone.
//
//    THE CURRENCY CAN CHANGE (D-139). Every amount keeps the currency it was
//    recorded in, so a change applies to new records only and relabels
//    nothing. (Round 1 of #966 locked it once money was recorded; the owner
//    chose per-record currencies instead, and the lock is gone.)
//
//    AMOUNTS WITH NO CURRENCY. A row saved while no currency was chosen, or
//    restored from a backup older than migration 283, holds ''. The page
//    counts them and offers to label them with a currency the administrator
//    CHOOSES (Currency::labelUnlabelled()): only a person knows what money an
//    old figure was, so nothing is guessed.
$currencyOwn          = Currency::ownOf(Site::id());
$currencyInstallation = Currency::ofInstallation();
$currencyOwnText      = Currency::ownStoredText(Site::id());
$currencyOwnUnusable  = $currencyOwnText !== '' && $currencyOwn === '';
$currencyInForce      = $currencyOwn !== '' ? $currencyOwn : $currencyInstallation;
$currencyChoices      = Currency::choices();
$currencySelected     = $currencyOwnText;
if ($currencySelected !== '' && isset($currencyChoices[$currencySelected]) === false) {
    $currencyChoices = [$currencySelected => $currencySelected . ' (not a currency the portal can use)'] + $currencyChoices;
}
$currencyCountryUses  = $countryInForce !== '' ? Currency::ofCountry($countryInForce) : '';
$currencySuggested    = $countryInForce !== '' ? Currency::suggestFor($countryInForce) : '';
$currencyPreselected  = false;
if ($currencyInForce === '' && $currencySelected === '' && $currencySuggested !== '') {
    $currencySelected    = $currencySuggested;
    $currencyPreselected = true;
}
$currencyUnlabelled = Currency::unlabelledCount($mysqli, Site::id());
$currencyAdvice = '';
if ($currencyCountryUses !== '' && $currencySuggested === '') {
    $currencyAdvice = Countries::name($countryInForce) . ' uses ' . $currencyCountryUses . '. '
        . Currency::whyNotChoosable($currencyCountryUses);
} elseif ($currencySuggested !== '' && $currencyInForce !== '' && $currencyInForce !== $currencySuggested) {
    $currencyAdvice = 'This organisation\'s currency is ' . $currencyInForce . ', and '
        . Countries::name($countryInForce) . ' uses ' . $currencySuggested . '.';
}

// 🏢 THE INSTALLATION CARD (#967, #991): the installation's OWN country and
//    currency — what every organisation that chose "Same as the installation"
//    follows. Drawn ONLY for a global administrator, who alone may change them
//    (the save handler refuses anybody else); an organisation's own
//    administrator sees the installation's values in the "Same as the
//    installation: …" options above and nothing they cannot use.
//
//    PREFILLED FROM THE INSTALLATION'S OWN ROWS, never the merged settings
//    (#674): the merged value is the open organisation's own where it has one,
//    so a global administrator opening this page inside such an organisation
//    would see THAT in the box, press Save untouched, and make it everyone's.
//    Countries::installationStoredText() and Currency::installationStoredText()
//    read the row with no organisation (`siteID IS NULL`) directly — the same
//    rows InstallationSettings::layer() holds, asked of the two classes that
//    decide what a stored country or currency MEANS, so this card and every
//    reader of the installation's value cannot disagree.
//
//    Text the row holds that is not usable (say "GBR", which the general
//    Settings editor could store before #967) is offered back, selected, with
//    a warning. Without it NO option would be selected, and a select with
//    none selected is a vote for its first option (#763) — "No country
//    chosen" — so an untouched Save would quietly have cleared it.
$mayChangeInstallation = App::isRootAdmin();
$installCountryText    = $mayChangeInstallation === true ? Countries::installationStoredText() : '';
$installCurrencyText   = $mayChangeInstallation === true ? Currency::installationStoredText() : '';
$installCountryChoices = Countries::choices();
if ($installCountryText !== '' && isset($installCountryChoices[$installCountryText]) === false) {
    $installCountryChoices = [$installCountryText => $installCountryText . ' (not on the portal\'s list)'] + $installCountryChoices;
}
$installCurrencyChoices = Currency::choices();
if ($installCurrencyText !== '' && isset($installCurrencyChoices[$installCurrencyText]) === false) {
    $installCurrencyChoices = [$installCurrencyText => $installCurrencyText . ' (not a currency the portal can use)'] + $installCurrencyChoices;
}

// 🌐 The "Web addresses" card. Everything about the portal's address comes
//    from PortalAddress, so this card, the dashboard and every e-mailed link
//    go by one answer.
$mayChangeAddresses = App::isRootAdmin();
$addressState       = PortalAddress::state();
$addressSaved       = PortalAddress::saved();
$addressInUse       = PortalAddress::fromRequest();
$addressForHere     = PortalAddress::base();
$ownAddressEach     = Site::isMultisiteEnabled() === true && Site::detectionMode() === Site::MODE_HOST;
// #903: the passkey name an administrator set, if any, so the help under the
// address box says what passkeys really follow.
$passkeyName        = \Portal\Core\PasskeyAddress::nameSetByAdministrator();
// 📧 The support e-mail address, read from THIS ORGANISATION'S OWN ROW — and
//    deliberately NOT from the merged settings.
//
//    WHY, because reading the merged value here looks right and is the #674
//    fault mirrored. The merged value is the organisation's own where it has
//    one and the INSTALLATION'S where it has not. Save writes the
//    organisation's row. So an organisation with no row of its own would open
//    the card, see the installation's address sitting in the box, press Save
//    without touching anything — and now hold its own copy of it. The hosting
//    provider changes the installation's address later and it reaches that
//    organisation never again. One press of Save per organisation produces
//    exactly the outcome migration 231 refuses to cause by copying rows down.
//    Found by the independent check of 30 October 2026, not by reading.
//
//    So the BOX holds only what this organisation has set, and what it would
//    inherit is shown beside it as words. An empty box therefore means
//    "inherit", not "show none" — see the handler, which deletes the row.
$supportOwnRow = (static function (): ?string {
    $stmt = App::db()->prepare('SELECT settingValue FROM tblSettings WHERE settingKey = ? AND siteID = ? LIMIT 1');
    if ($stmt === false) {
        return null;
    }
    $key  = 'portal.support.email';
    $site = Site::id();
    $stmt->bind_param('si', $key, $site);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row === null ? null : trim((string) $row['settingValue']);
})();
$supportEmail       = $supportOwnRow ?? '';
// What this organisation would fall back to.
//
//    THROUGH InstallationSettings::layer(), NOT `$SETTINGS_INSTALLATION`. The
//    settings loader does keep that array beside `$SETTINGS` — but **a page
//    inherits only `$mysqli` and `$SETTINGS`** and nothing else, which is the
//    standing rule in `.claude/rules/app-pages.md`. So reading it here gave
//    `null` every time, the help text silently took its "there is nothing to
//    fall back to" branch, and the page told administrators the opposite of
//    the truth. It looked right in review and was caught by a failing check in
//    section O of access-pages-selftest.php — which is the only reason this
//    comment can be specific.
$supportInherited   = trim((string) (InstallationSettings::layer()['portal']['support']['email'] ?? ''));

// 🔒 ONE lock, on ONE of the two boxes, because this card now holds settings at
//    two levels (#677). The portal's own web address is installation-wide and
//    decides where every e-mailed link points, so it stays with a global
//    administrator (#500). The support e-mail address belongs to the
//    organisation, so any administrator of it may set it and its box is never
//    locked — there is deliberately no second variable for that, because a
//    constant empty string reads like a switch somebody could turn.
//
//    Remember that **a disabled control is not submitted at all**, which is
//    what makes this safe rather than merely tidy: an ordinary administrator's
//    Save carries no `portalAddress` field, the handler sees it was not sent
//    and leaves `site.url` alone. Were it merely read-only instead of
//    disabled, the browser would send the value back and the handler would
//    rewrite a setting that person may not change.
$addressesLocked    = $mayChangeAddresses === false ? ' disabled' : '';
$e                  = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');


$csrf = htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8');

// 🗺️ Preview map — only when coords are already set (opt-in page-scoped
//    CSP widening, #386 precedent).
if ($hasCoords === true) {
    $cspImgExtra = 'https://*.tile.openstreetmap.org';
}

$pageTitle   = 'Organisation address';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Settings' => Site::url('admin/settings'), 'Organisation' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-house-chimney me-2"></i>Organisation address</h1>
<p class="text-secondary">
    <?php /* This said the address "feeds public pages, feeds, and branding ... for this install".
              Both halves were wrong by #677: searched on 30 October 2026, NOTHING outside this page
              reads any of the nine `org.*` keys, and the address belongs to this organisation rather
              than to the installation. Said plainly instead, so nobody fills it in expecting it to
              appear somewhere. */ ?>
    This organisation's postal address and map position. They are recorded here for its own
    records; nothing in the portal displays them to members yet.
</p>

<div class="card mb-4">
    <div class="card-body">
        <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/settings/organisation/save'), ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <?php portal_location_input([
                'values'      => $values,
                'compact'     => false,
                'lookup'      => true,
                // 🏛️ D-183: the organisation's own address is a public place.
                'addressKind' => 'public',
                'w3wSuggest'  => true,
                // 🌍 The country is a list drawn just below, not the shared
                //    form's two-letter box (#942).
                'showCountry' => false,
            ]); ?>
            <div class="row g-3 mt-0">
                <div class="col-12 col-md-6">
                    <label class="form-label" for="countryCode"><?php echo $e(t('location.country')); ?></label>
                    <select class="form-select" id="countryCode" name="countryCode" aria-describedby="countryHelp">
                        <option value=""<?php echo $countrySelected === '' ? ' selected' : ''; ?>><?php echo $e($countryInstallation !== ''
                            ? 'Same as the installation: ' . Countries::name($countryInstallation)
                            : 'Same as the installation (none chosen yet)'); ?></option>
                        <?php foreach ($countryChoices as $code => $countryName): ?>
                            <option value="<?php echo $e((string) $code); ?>"<?php echo (string) $code === $countrySelected ? ' selected' : ''; ?>><?php echo $e($countryName); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text" id="countryHelp">
                        <?php if ($countryInstallation !== ''): ?>
                            Each organisation can be in its own country. &ldquo;Same as the installation&rdquo; follows the
                            installation&rsquo;s country, <?php echo $e(Countries::name($countryInstallation)); ?>, and goes on
                            following it if that changes.
                        <?php else: ?>
                            Each organisation can be in its own country. No country was chosen for the whole installation, so
                            &ldquo;Same as the installation&rdquo; means no country is known: new venues then need one typed in.
                        <?php endif; ?>
                    </div>
                    <?php if ($countryOwnUnusable === true): ?>
                        <div class="alert alert-warning small mt-2 mb-0" role="note" data-country-unusable><?php echo $e(
                            'This organisation\'s country is stored as "' . $countryOwnText . '", which is not a two-letter country code, '
                            . 'so the portal ignores it and uses '
                            . ($countryInstallation !== '' ? 'the installation\'s country, ' . Countries::name($countryInstallation) : 'no country at all')
                            . '. Choose a country from the list and save to put it right. Saving with it unchanged keeps it as it is.'
                        ); ?></div>
                    <?php endif; ?>
                    <?php if ($zoneAdvice !== ''): ?>
                        <div class="alert alert-warning small mt-2 mb-0" role="note"><?php echo $e($zoneAdvice); ?></div>
                    <?php endif; ?>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="currency">Currency</label>
                    <select class="form-select" id="currency" name="currency" aria-describedby="currencyHelp">
                        <option value=""<?php echo $currencySelected === '' ? ' selected' : ''; ?>><?php echo $e($currencyInstallation !== ''
                            ? 'Same as the installation: ' . $currencyInstallation
                            : 'Same as the installation (none chosen)'); ?></option>
                        <?php foreach ($currencyChoices as $code => $currencyName): ?>
                            <option value="<?php echo $e((string) $code); ?>"<?php echo (string) $code === $currencySelected ? ' selected' : ''; ?>><?php echo $e($currencyName); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text" id="currencyHelp">
                        The currency new records take: a gift, a claim, a project or a payment is recorded in it unless
                        the record says otherwise.
                        <?php if ($currencyPreselected === true): ?>
                            Suggested from the country, <?php echo $e(Countries::name($countryInForce)); ?>: <strong>check it, and save to keep it.</strong>
                        <?php elseif ($currencyInForce === ''): ?>
                            No currency is chosen yet, so amounts are shown as plain numbers and no payment can be taken.
                        <?php endif; ?>
                        Changing it affects new records only: every amount already recorded keeps the currency it was recorded in.
                    </div>
                    <?php if ($currencyOwnUnusable === true): ?>
                        <div class="alert alert-warning small mt-2 mb-0" role="note"><?php echo $e(
                            'This organisation\'s currency is stored as "' . $currencyOwnText . '", which is not a currency the portal can use, '
                            . 'so ' . ($currencyInstallation !== '' ? 'the installation\'s, ' . $currencyInstallation . ',' : 'no currency') . ' is used instead.'
                        ); ?></div>
                    <?php endif; ?>
                    <?php if ($currencyAdvice !== ''): ?>
                        <div class="alert alert-warning small mt-2 mb-0" role="note" data-currency-advice><?php echo $e($currencyAdvice); ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="mt-3">
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>Save address</button>
            </div>
        </form>
        <?php if ($currencyUnlabelled === null): ?>
            <div class="alert alert-warning small mt-3 mb-0" role="note" data-currency-unlabelled="unknown">
                The portal could not count whether any amounts were saved with no currency. Nothing has been changed; try again later.
            </div>
        <?php elseif ($currencyUnlabelled > 0): ?>
            <?php // 🏷️ A separate small form, so labelling is a deliberate act of its own (#966, D-139). ?>
            <form method="post" action="<?php echo $e(Site::url('admin/settings/organisation/save')); ?>" class="border rounded p-3 mt-3" data-currency-unlabelled="<?php echo (int) $currencyUnlabelled; ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <input type="hidden" name="form" value="label-currency">
                <p class="small mb-2"><strong><?php echo (int) $currencyUnlabelled; ?> amount<?php echo $currencyUnlabelled === 1 ? ' was' : 's were'; ?> saved with no currency</strong>
                    (before a currency was chosen, or from an older backup). They are shown as plain numbers and counted on their own in every total.
                    If you know what money they were, choose it here. This labels only those amounts; nothing that already has a currency changes, and it cannot be undone from this page.</p>
                <div class="d-flex gap-2 align-items-end flex-wrap">
                    <div>
                        <label class="form-label small" for="labelCurrency">They were in</label>
                        <select class="form-select form-select-sm" id="labelCurrency" name="labelCurrency" required>
                            <option value="" selected>Choose a currency</option>
                            <?php foreach (Currency::choices() as $code => $currencyName): ?>
                                <option value="<?php echo $e((string) $code); ?>"><?php echo $e($currencyName); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-sm btn-outline-primary">Label them</button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($mayChangeInstallation === true): ?>
<!-- 🏢 The installation's own country and currency (#967, #991). Global administrators only. -->
<div class="card mb-4" id="installation">
    <div class="card-body">
        <h2 class="h5"><i class="fa-solid fa-building me-2"></i>The whole installation</h2>
        <p class="text-secondary small">
            Every organisation on this installation that has chosen &ldquo;Same as the installation&rdquo; for its
            country or currency follows these two. An organisation that has chosen its own is not changed by them.
            Only a global administrator sees this card and can change them.
        </p>
        <?php
        // 🏢 The ONE notice (#943) when the organisation this page is open in
        //    has its own value for either: the boxes below show the
        //    installation's, which is not what this organisation is using.
        //    Names only, never values.
        $installWideDiffering = InstallationSettings::differsHere(\Portal\Core\Countries::SETTING, \Portal\Core\Currency::SETTING);
        require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'install-wide-notice.php';
        ?>
        <form method="post" action="<?php echo $e(Site::url('admin/settings/organisation/save')); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="form" value="installation">
            <?php /* #875's shape: the value each box was DRAWN with goes back beside it,
                     so the handler writes a box only when it was changed here. An older
                     tab saved untouched then cannot put back a value changed since. */ ?>
            <input type="hidden" name="installationCountryCodeDrawn" value="<?php echo $e($installCountryText); ?>">
            <input type="hidden" name="installationCurrencyDrawn" value="<?php echo $e($installCurrencyText); ?>">
            <div class="row g-3">
                <div class="col-12 col-md-6">
                    <label class="form-label" for="installationCountryCode">The installation&rsquo;s country</label>
                    <select class="form-select" id="installationCountryCode" name="installationCountryCode" aria-describedby="installationCountryHelp">
                        <option value=""<?php echo $installCountryText === '' ? ' selected' : ''; ?>>No country chosen</option>
                        <?php foreach ($installCountryChoices as $code => $countryName): ?>
                            <option value="<?php echo $e((string) $code); ?>"<?php echo (string) $code === $installCountryText ? ' selected' : ''; ?>><?php echo $e($countryName); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text" id="installationCountryHelp">
                        The country new organisations start from, and the one organisations following the installation are in.
                        With no country chosen, new venues of those organisations need one typed in.
                    </div>
                    <?php if ($installCountryText !== '' && $countryInstallation === ''): ?>
                        <div class="alert alert-warning small mt-2 mb-0" role="note" data-installation-country-unusable><?php echo $e(
                            'The installation\'s country is stored as "' . $installCountryText . '", which is not a two-letter country code, '
                            . 'so the portal ignores it: organisations following the installation have no country. Choose a country from '
                            . 'the list and save to put it right. Saving with it unchanged keeps it as it is.'
                        ); ?></div>
                    <?php endif; ?>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="installationCurrency">The installation&rsquo;s currency</label>
                    <select class="form-select" id="installationCurrency" name="installationCurrency" aria-describedby="installationCurrencyHelp">
                        <option value=""<?php echo $installCurrencyText === '' ? ' selected' : ''; ?>>No currency chosen</option>
                        <?php foreach ($installCurrencyChoices as $code => $currencyName): ?>
                            <option value="<?php echo $e((string) $code); ?>"<?php echo (string) $code === $installCurrencyText ? ' selected' : ''; ?>><?php echo $e($currencyName); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text" id="installationCurrencyHelp">
                        The currency new records take in organisations that follow the installation. Changing it affects new
                        records only: every amount already recorded keeps the currency it was recorded in. Spending with
                        outside companies (AI assistant, translation, text messages, transcription) is recorded in each
                        company&rsquo;s own currency and is not affected. A monthly limit you have already saved keeps its
                        number and is read in the new currency: it is not converted.
                    </div>
                    <?php if ($installCurrencyText !== '' && $currencyInstallation === ''): ?>
                        <div class="alert alert-warning small mt-2 mb-0" role="note" data-installation-currency-unusable><?php echo $e(
                            'The installation\'s currency is stored as "' . $installCurrencyText . '", which is not a currency the portal '
                            . 'can use, so organisations following the installation have no currency. Choose one from the list and save '
                            . 'to put it right. Saving with it unchanged keeps it as it is.'
                        ); ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="mt-3">
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>Save the installation&rsquo;s country and currency</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($hasCoords === true): ?>
    <div class="card mb-4">
        <div class="card-header">Preview</div>
        <div class="card-body">
            <?php portal_location_display([
                'address' => $values,
                'lat'     => (float) $values['lat'],
                'lng'     => (float) $values['lng'],
                'w3w'     => $values['w3w'] !== '' ? $values['w3w'] : null,
                'showMap' => true,
                'mapId'   => 'orgAddressMap',
            ]); ?>
        </div>
    </div>
<?php endif; ?>

<?php
// 📜 The notice on the sign-in page. Filled from THIS ORGANISATION'S OWN ROW and
//    never from the merged settings, for the reason the support e-mail box
//    gives (#674, #677): a Save that touched nothing must not turn the
//    installation's words into this organisation's own.
$noticeOwn = (static function (): string {
    $stmt = App::db()->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ? LIMIT 1');
    if ($stmt === false) {
        return '';
    }
    $key  = 'portal.signin.notice';
    $site = Site::id();
    $stmt->bind_param('si', $key, $site);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row === null ? '' : (string) $row['settingValue'];
})();
$noticeInherited = trim((string) (InstallationSettings::layer()['portal']['signin']['notice'] ?? ''));
if ($noticeInherited === '') {
    $noticeInherited = t('auth.terms_notice', ['site_name' => $SETTINGS['site']['name'] ?? 'This portal']);
}
?>
<div class="card mb-4" id="sign-in-notice">
    <div class="card-body">
        <h2 class="h5"><i class="fa-solid fa-note-sticky me-2"></i>Notice on the sign-in page</h2>
        <form method="post" action="<?php echo $e(Site::url('admin/settings/organisation/save')); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="form" value="sign-in-notice">
            <label for="signInNotice" class="form-label">Your own words</label>
            <textarea class="form-control" id="signInNotice" name="signInNotice" rows="3" maxlength="1000"
                      aria-describedby="signInNoticeHelp"><?php echo $e($noticeOwn); ?></textarea>
            <div id="signInNoticeHelp" class="form-text">
                Shown under the sign-in form, to anybody who opens this organisation's sign-in page. Plain text, up to
                1,000 characters. Leave it empty to show:
                <span class="d-block fst-italic mt-1"><?php echo $e($noticeInherited); ?></span>
                The portal keeps a record of sign-ins and changes, so if you write your own it is good to still say so.
            </div>
            <div class="mt-3">
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>Save notice</button>
            </div>
        </form>
    </div>
</div>

<!-- 🌐 Web addresses (#500). One column on a phone, two from a large screen up;
     the long example addresses may break across lines (text-break) so nothing
     runs off the side of a narrow screen. -->
<div class="card mb-4" id="web-addresses">
    <div class="card-body">
        <h2 class="h5"><i class="fa-solid fa-globe me-2"></i>Web addresses</h2>
        <p class="text-secondary small">
            <?php /* This said "These two are for the whole installation: every organisation on it
                      uses them." Since #677 that is true of the portal's address and FALSE of the
                      support address, which belongs to this organisation — and the old sentence sat
                      a few lines above the new note saying the opposite. */ ?>
            The address of the portal is for the whole installation: every organisation on it uses it.
            The support e-mail address is this organisation's own.
            <?php if ($mayChangeAddresses === true): ?>
                The last box is the one every organisation without its own uses instead.
            <?php endif; ?>
        </p>

        <?php if ($addressState === PortalAddress::STATE_UNUSABLE): ?>
            <div class="alert alert-warning small" role="alert">
                What is stored as the portal's address is not a usable web address, so the portal is ignoring it.
                Type the address again below and save.
            </div>
        <?php elseif ($addressState === PortalAddress::STATE_UNREADABLE): ?>
            <div class="alert alert-danger small" role="alert">
                The portal's address could not be read from the database just now, so e-mails are being sent without links.
                Try this page again; if it keeps happening, look at Admin, Errors.
            </div>
        <?php elseif ($addressState === PortalAddress::STATE_SET && $addressInUse !== '' && $addressForHere !== $addressInUse): ?>
            <div class="alert alert-warning small text-break" role="alert">
                Links in e-mails begin with <code><?php echo $e($addressForHere); ?></code>,
                but you are using the portal at <code><?php echo $e($addressInUse); ?></code> right now.
                If the second one is right,
                <?php echo $mayChangeAddresses === true ? 'correct the address below' : 'ask a global administrator to correct the address below'; ?><?php echo $ownAddressEach === true ? ', or this organisation\'s own address at Admin, Organisations' : ''; ?>.
            </div>
        <?php endif; ?>

        <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/settings/organisation/save'), ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="form" value="web-addresses">
            <div class="row g-3">
                <div class="col-12 col-lg-6">
                    <label for="portalAddress" class="form-label">The address of this portal</label>
                    <input type="text" inputmode="url" class="form-control" id="portalAddress" name="portalAddress"
                           maxlength="255" autocomplete="off" autocapitalize="none" spellcheck="false"
                           value="<?php echo $e($addressSaved); ?>" aria-describedby="portalAddressHelp"<?php echo $addressesLocked; ?>>
                    <div id="portalAddressHelp" class="form-text text-break">
                        The address people type to reach this portal, with nothing after the name:
                        for example <code>https://portal.example.org</code>.
                        Every link in an e-mail the portal sends begins with it.
                        <?php /* #903: what passkeys are tied to (Portal\Core\PasskeyAddress). Said here
                                 because this box is where a change that strands them is made — but ONLY
                                 when passkeys really follow this box. They do not when an administrator
                                 has set a passkey name of their own (`auth.webauthn.rpID`), and in "own
                                 address each" mode they follow each organisation's own name, this box
                                 giving only the http/https part and the port. The first version printed
                                 the warning unconditionally, which was untrue in both (independent check,
                                 round 1). Round 2 then found each branch's wording untrue in a case it
                                 did not name: a passkey also needs the page to be AT the portal's address
                                 exactly (the origin check compares it whole), the default organisation in
                                 "own address each" mode with no name of its own follows THIS box, and an
                                 EMPTY box means passkeys follow whatever name people use. Each branch now
                                 says only what Portal\Core\PasskeyAddress really does in that state. */ ?>
                        <?php if ($passkeyName !== ''): ?>
                            Passkeys are tied to the name <code><?php echo $e($passkeyName); ?></code>, set for them
                            separately (the <?php echo \Portal\Core\SettingLabels::mention('auth.webauthn.rpID'); ?> setting). They work only on the portal's
                            own address, and only while that address is <code><?php echo $e($passkeyName); ?></code>
                            or a name under it: before changing it to a name outside that, change the passkey setting
                            too, and members will have to add their passkeys again.
                        <?php elseif ($ownAddressEach === true): ?>
                            <?php /* Round 4: two sentences about changing only the http/https part or the
                                     port were added here and removed again — they told an administrator who
                                     had recorded a REAL move to undo it. A passkey is tied to the name alone,
                                     so no passkey is lost that way; nothing more is said about it. */ ?>
                            Passkeys follow each organisation's own address (Admin, Organisations), and the portal's
                            address (this box, or while it is empty the name people use) for an organisation with none
                            of its own: changing any of those to a different name stops the passkeys made at the old
                            name working, and they have to be added again.
                        <?php elseif ($addressSaved !== ''): ?>
                            Passkeys are tied to the name in it and work only at this address: if you change it to a
                            different name, passkeys members made at the old name stop working and have to be added
                            again.
                        <?php else: ?>
                            While it is empty, passkeys are tied to the name people use to reach the portal. Setting it
                            to a different name stops the passkeys made at the old name working, and they have to be
                            added again.
                        <?php endif; ?>
                        <?php if ($addressSaved === ''): ?>
                            <strong>It is not set.</strong> Until it is, each link uses the address of whatever
                            request caused the e-mail, and a visitor can choose that.
                        <?php endif; ?>
                        <?php if ($addressInUse !== ''): ?>
                            You are using the portal at <code><?php echo $e($addressInUse); ?></code> right now.
                        <?php endif; ?>
                        <?php if ($ownAddressEach === true): ?>
                            Each organisation here has an address of its own (Admin, Organisations). A link for an
                            organisation uses that organisation's name, with the http or https part, and any port,
                            taken from this address.
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-12 col-lg-6">
                    <label for="supportEmail" class="form-label">Support e-mail address</label>
                    <input type="email" class="form-control" id="supportEmail" name="supportEmail" maxlength="254"
                           autocomplete="off" value="<?php echo $e($supportEmail); ?>" aria-describedby="supportEmailHelp">
                    <div id="supportEmailHelp" class="form-text">
                        Shown on the Help page "Getting Support" and at the foot of e-mails the portal sends,
                        for this organisation.
                        <?php if ($supportInherited !== ''): ?>
                            Leave it empty and this organisation uses the installation's address,
                            <code><?php echo $e($supportInherited); ?></code>.
                        <?php else: ?>
                            Leave it empty to show none: the installation has no address to fall back to,
                            so the Help page then tells people to ask an administrator.
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($mayChangeAddresses === true): ?>
                    <?php /* #684: the installation's own row. FILLED FROM THE LAYER ($supportInherited), never
                              from $SETTINGS: that holds this organisation's address where it has one, and one
                              press of Save would hand it to every organisation (#674). The hidden field says what
                              the box was drawn with, so an older tab saved untouched writes nothing (the whole-
                              installation card's rule). A stored value that is not an address gets a plain text
                              box, or the browser would refuse to send the whole form. */ ?>
                    <div class="col-12 col-lg-6 offset-lg-6">
                        <label for="sharedSupportEmail" class="form-label">Support e-mail address for every organisation without its own</label>
                        <input type="<?php echo $supportInherited === '' || filter_var($supportInherited, FILTER_VALIDATE_EMAIL) !== false ? 'email' : 'text'; ?>"
                               class="form-control" id="sharedSupportEmail" name="sharedSupportEmail" maxlength="254"
                               autocomplete="off" value="<?php echo $e($supportInherited); ?>" aria-describedby="sharedSupportEmailHelp">
                        <input type="hidden" name="sharedSupportEmailDrawn" value="<?php echo $e($supportInherited); ?>">
                        <div id="sharedSupportEmailHelp" class="form-text">
                            One address for the whole installation. An organisation that has not set its own shows it
                            on the Help page "Getting Support" and at the foot of its e-mails. Leave it empty for
                            none. Only a global administrator can see or change this box.
                        </div>
                    </div>
                <?php endif; ?>
            </div>
            <div class="mt-3">
                <?php /* 💾 The button is here for every administrator now (#677), because the
                          support e-mail address on this card belongs to the organisation. Before,
                          the whole card was read-only for anybody but a global administrator, so
                          an administrator could not set the support address their own members are
                          told to write to. The portal's address above is still theirs alone, and
                          the note says so rather than leaving somebody to wonder why one box is
                          greyed out. */ ?>
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>Save web addresses</button>
                <?php if ($mayChangeAddresses === false): ?>
                    <p class="text-secondary small mb-0 mt-2">
                        The support e-mail address is this organisation's own, so you can change it here.
                        The address of the portal applies to every organisation on this installation,
                        so only a global administrator can change that one.
                    </p>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<a href="<?php echo htmlspecialchars(Site::url('admin/settings'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-arrow-left me-1"></i>Settings</a>

<?php
portal_location_map_assets(App::cspNonce());
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
