<?php
// Path: public_html/admin/settings/qr/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — QR provider configuration 🔳
 * -----------------------------------------------------------------------------
 * Pick local generation vs the external CueRCode tracked-QR service.
 *
 * CueRCode integration (#275 — repo: github.com/MWBMPartners/CueRCode):
 *   When provider='cuercode' and credentials are set, Portal\Core\Qr
 *   first calls CueRCode to register the content + receive a tracking
 *   URL, then encodes the tracking URL into the QR. Scans flow through
 *   CueRCode (analytics) before landing on the underlying portal page.
 *
 * The adapter shape in Portal\Core\Qr::resolveContent() targets a generic
 * { POST /register, body: {url, purpose}, response: {tracking_url} }
 * contract. Update the request shape to match CueRCode's actual API
 * once the project ships its public spec.
 *
 * WHO MAY SAVE HERE, AND WHY IT IS NARROWER THAN WHO MAY LOOK
 * -----------------------------------------------------------------------------
 * The form on this page saves portal-wide rows (the INSERT below puts NULL in
 * the siteID column), so the QR provider and the CueRCode account apply to
 * EVERY organisation on the installation.
 *
 * Until 13 September 2026 the only check was App::isAdmin(), which is true for
 * an administrator of a SINGLE organisation as well as for a global
 * administrator (see web/_core/App.php). So an administrator of one
 * organisation could point every organisation's QR codes at a tracking
 * service and account of their own choosing — and, as the note above
 * explains, scans then pass through that service before reaching the portal.
 * The owner decided that settings affecting every organisation are for a
 * global administrator only.
 *
 * An administrator of one organisation can still open the page. They see it
 * read-only: the reason on the page, every field disabled and no Save button.
 * That is a courtesy only. The refusal in the handler below is what enforces
 * the rule, because a form can be sent without ever opening the page.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.2.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/275
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/495
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/943
 * @link      https://github.com/MWBMPartners/CueRCode
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\InstallationSettings;
use Portal\Core\Logger;
use Portal\Core\PortalAddress;
use Portal\Core\Qr;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}

// 🛡️ Looking is allowed for any administrator; saving is not. See the note in
//    the file header for why. Worked out once and used by both the handler and
//    the form below, so the two can never disagree.
$mayChangePortalWideSettings = App::isRootAdmin();

$flash = '';
$flashType = 'info';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 🔑 The form token is checked exactly ONCE per request, and only then is
    //    the person's permission looked at.
    //
    //    WHAT WAS WRONG: the first version of this handler asked
    //    Auth::verifyCsrf() in the refusal branch AND again in the save branch.
    //    A successful check replaces the token with a new one (see
    //    Auth::verifyCsrf() in web/_core/Auth.php — it does that so a captured
    //    form cannot be replayed). So for a global administrator the first
    //    check passed and used the token up, and the second check then compared
    //    the form against a token that no longer existed and failed. The save
    //    never ran, nothing was written and no message appeared: Save looked as
    //    if it worked and did nothing.
    //
    //    Asking once and keeping the answer in a variable cannot go wrong that
    //    way, however the branches below are rearranged later.
    $tokenIsValid = Auth::verifyCsrf($_POST['csrf_token'] ?? '');

    if ($tokenIsValid === false) {
        // 🚫 Missing, wrong or expired token (for example the page was left
        //    open for a long time, or the request came from another website).
        //    This used to be ignored in silence, which reads as "Save is
        //    broken". Nothing is written and nothing is logged, so a forged
        //    request from another website cannot fill the activity log.
        $flash = 'This form had expired or was not sent from this page, so nothing '
            . 'has been changed. Please try again.';
        $flashType = 'danger';
    } elseif ($mayChangePortalWideSettings === false) {
        // 🚧 Refused BEFORE anything is written: every key on this page is
        //    portal-wide, so this one check covers the whole form. The refusal
        //    is worded rather than a bare "forbidden", because an administrator
        //    who presses Save and is told nothing assumes the portal is broken
        //    and tries again. It sits after the form-token check, so a forged
        //    request from another website cannot fill the activity log with
        //    refusals.
        $flash = 'These settings are portal-wide: they apply to every '
            . 'organisation on this installation, not only yours. Only a global '
            . 'administrator can change them. Nothing has been changed.';
        $flashType = 'danger';
        Logger::activity(
            'SettingsGroupSaveRefused',
            'Refused: portal-wide settings group "qr" may only be changed by a global administrator',
            $_SESSION['user_id'] ?? null
        );
    } else {
        // 💾 Only a global administrator with a valid token reaches this point.
        $db = App::db();

        // The two ordinary, non-secret settings.
        //
        // 📥 EACH IS WRITTEN ONLY WHEN ITS FIELD ARRIVED (#943, the #936/#677 rule).
        //    WHAT WAS WRONG: a request without `provider` stored 'local' and one
        //    without `endpoint` stored '' — so a form missing a field (an old copy of
        //    the page, or the radio group with neither button ticked, which sends
        //    nothing at all) quietly changed a setting nobody touched. A provider that
        //    arrived but is not one of the two offered is still stored as 'local', as
        //    before: that is a choice somebody made, of something this page offers.
        $values = [];
        if (array_key_exists('provider', $_POST) === true) {
            $values['portal.qr.provider'] = in_array($_POST['provider'], ['local', 'cuercode'], true) === true
                ? (string) $_POST['provider']
                : 'local';
        }
        if (array_key_exists('endpoint', $_POST) === true) {
            $values['portal.qr.cuercode.api_endpoint'] = is_string($_POST['endpoint']) === true ? trim($_POST['endpoint']) : '';
        }

        // 🔐 The CueRCode API key is a secret, and is handled separately.
        //
        //    WHAT WAS WRONG, three things at once:
        //
        //    1. A blank box wiped the stored key. The key was written on every
        //       save whatever was typed, yet the form says "Leave empty to keep
        //       current" — and the box is always empty when the page opens,
        //       because a saved secret is never put back into the page. So
        //       changing only the provider or the address quietly deleted the
        //       key.
        //    2. It was stored as plain, readable text, even though the row is
        //       marked isSensitive = 1 ("encrypted at rest") and the form
        //       promised encryption.
        //    3. On an installation where the row did not already exist, the
        //       INSERT also copied the key into defaultValue, so a readable copy
        //       of the secret sat in the "default" column as well.
        //
        //    NOW: a blank box leaves the stored key alone (nothing is written to
        //    that row at all). A new key is encrypted with encrypt_setting()
        //    from web/_core/bootstrap.php — the same helper every other secret
        //    setting uses, for example web/_apps/payments/save.php and
        //    web/_apps/admin/captcha/save.php — and stored with isSensitive = 1.
        //    defaultValue is set to '' (what migration 085 seeds for this key),
        //    which also clears any copy an earlier save left there.
        //
        //    What this CANNOT do: a key saved as plain text by the old code is
        //    not converted. It stays as it is until somebody types the key in
        //    again. There is also no way to remove a key from this page; choose
        //    the Local provider and the key is simply not used.
        $newApiKey = trim((string) ($_POST['api_key'] ?? ''));
        $encryptedApiKey = null;

        try {
            // Encrypt FIRST, before anything is written, so that a missing
            // encryption key file stops the whole save instead of leaving the
            // provider changed and the secret unsaved. If the helper does not
            // exist at all, refuse rather than fall back to storing the secret
            // as readable text.
            if ($newApiKey !== '') {
                if (function_exists('encrypt_setting') === false) {
                    throw new \RuntimeException('the encryption helper is not available, so the API key was not stored.');
                }
                $encryptedApiKey = encrypt_setting($newApiKey);
            }

            foreach ($values as $key => $val) {
                $stmt = $db->prepare(
                    'INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) '
                    . 'VALUES (NULL, ?, ?, ?, 0) '
                    . 'ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), isSensitive = VALUES(isSensitive)'
                );
                if ($stmt !== false) {
                    $stmt->bind_param('sss', $key, $val, $val);
                    $stmt->execute();
                    $stmt->close();
                }
            }

            if ($encryptedApiKey !== null) {
                $stmt = $db->prepare(
                    "INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) "
                    . "VALUES (NULL, 'portal.qr.cuercode.api_key', ?, '', 1) "
                    . "ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), defaultValue = '', isSensitive = 1"
                );
                if ($stmt !== false) {
                    $stmt->bind_param('s', $encryptedApiKey);
                    $stmt->execute();
                    $stmt->close();
                }
            }

            $flash = $encryptedApiKey !== null
                ? 'QR settings saved, including the new API key.'
                : 'QR settings saved. The API key was left as it was.';
            $flashType = 'success';
            // 🪞 The boxes below are drawn from what is stored, and start-up read
            //    that before this save; so what was just written is laid over it,
            //    or the page would show the old values beside "saved".
            $qrJustSaved = $values;
            if ($encryptedApiKey !== null) {
                $qrJustSaved['portal.qr.cuercode.api_key'] = 'set';
            }
        } catch (\Throwable $e) {
            $flash = 'Save failed: ' . $e->getMessage();
            $flashType = 'danger';
        }
    }
}

// 🏢 FROM THE INSTALLATION'S OWN ROWS, never the merged settings (#943, #674). The
//    save above writes all three installation-wide (`siteID IS NULL`), so the boxes
//    show THAT row. WHAT WAS WRONG: they were read from the merged settings, where the
//    open organisation's own row has already won, so a global administrator who
//    opened this page inside such an organisation saw ITS provider and address,
//    pressed Save untouched, and made them every organisation's. The check found it
//    only once it read a page that is its own saver (#936).
$qrJustSaved = $qrJustSaved ?? [];
$qrStored    = static fn (string $key): string => (string) ($qrJustSaved[$key] ?? InstallationSettings::value($key) ?? '');
$provider = $qrStored('portal.qr.provider');
$provider = $provider !== '' ? $provider : 'local';
$endpoint = $qrStored('portal.qr.cuercode.api_endpoint');
// 🔒 Read only to learn whether a key is SET, for the hint in the empty box; the box
//    itself is never filled, so the key never reaches the page.
$apiKey   = $qrStored('portal.qr.cuercode.api_key');
$installWideDiffering = InstallationSettings::differsHere('portal.qr');
// 🔒 Always eight dots. This used to print one dot per character of the key
//    (between 8 and 24). For a key saved on this page that gave nothing away,
//    but only because the portal never decrypted a stored secret (#497): the
//    length counted was the scramble's, always over 24. (A key typed into the
//    old Settings edit box was stored readable, and its length did show.) Now
//    that the portal does decrypt, the same line would have told anybody who
//    can open this page, administrators of one organisation included, how
//    long the real key is.
$apiKeyMasked = $apiKey !== '' ? str_repeat('•', 8) : '';

$pageTitle   = 'QR Code Settings';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Settings' => Site::url('admin/settings'), 'QR Codes' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf = Auth::csrfToken();

// Sample QR for preview: this portal's own front page, from PortalAddress
// (#500). It used to read a `site.url` setting that nothing seeded, so the
// sample was always a QR code for a made-up address that opens nothing.
// '' means the portal has no address to give; the card below then says
// where to set one and draws no code.
$portalUrl = PortalAddress::absolute('');
?>

<h1 class="mb-3"><i class="fa-solid fa-qrcode me-2"></i>QR Codes</h1>
<p class="text-muted">Pick local generation or the external <a href="https://github.com/MWBMPartners/CueRCode" target="_blank" rel="noopener">CueRCode</a> tracked-QR service.</p>

<?php if ($flash !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flash, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<?php
// 🔒 Added to every control when the person looking may not save. This is a
//    COURTESY, not the control: a disabled field is only a hint to the browser
//    and anybody can send the form anyway. The refusal in the save handler at
//    the top of this file is what actually enforces the rule.
$readOnlyAttr = $mayChangePortalWideSettings === false ? ' disabled' : '';
?>

<?php if ($mayChangePortalWideSettings === false): ?>
    <!-- 👀 Read-only notice. Shown instead of letting somebody fill the form in
         and only find out it was refused after they pressed Save. -->
    <div class="alert alert-info">
        <i class="fa-solid fa-circle-info me-2"></i>
        These settings apply to <strong>every organisation</strong> on this
        installation, not only yours, so only a global administrator can change
        them. You can see the current choice here.
    </div>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'install-wide-notice.php'; ?>

<div class="row g-3">
    <div class="col-md-8">
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="card mb-3">
                <div class="card-body">
                    <h2 class="h6 mb-3">Provider</h2>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="provider" id="p_local" value="local" <?php echo $provider === 'local' ? 'checked' : ''; ?><?php echo $readOnlyAttr; ?>>
                        <label class="form-check-label" for="p_local">
                            <strong>Local</strong> — generate in-portal with no external dependency.
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="provider" id="p_cuer" value="cuercode" <?php echo $provider === 'cuercode' ? 'checked' : ''; ?><?php echo $readOnlyAttr; ?>>
                        <label class="form-check-label" for="p_cuer">
                            <strong>CueRCode</strong> — tracked QRs via the MWBM CueRCode service. Scans flow through CueRCode for analytics before landing on the portal page.
                        </label>
                    </div>
                </div>
            </div>

            <div class="card mb-3" data-portal-show-when="provider=cuercode">
                <div class="card-body">
                    <h2 class="h6">CueRCode credentials</h2>
                    <p class="form-text mb-2">Required only when provider = CueRCode.</p>
                    <div class="mb-2">
                        <label class="form-label small">API endpoint</label>
                        <input type="url" name="endpoint" class="form-control form-control-sm" placeholder="https://api.cuercode.example/v1"
                               value="<?php echo htmlspecialchars($endpoint, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $readOnlyAttr; ?>>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">API key</label>
                        <input type="password" name="api_key" class="form-control form-control-sm" autocomplete="new-password"
                               placeholder="<?php echo $apiKeyMasked !== '' ? htmlspecialchars($apiKeyMasked, ENT_QUOTES, 'UTF-8') . ' (currently set)' : 'unset'; ?>"<?php echo $readOnlyAttr; ?>>
                        <div class="form-text">Stored encrypted via the existing settings sensitive-value pipeline. Leave empty to keep current.</div>
                    </div>
                </div>
            </div>

            <?php if ($mayChangePortalWideSettings === true): ?>
                <button type="submit" class="btn btn-primary">Save</button>
            <?php endif; ?>
            <a href="<?php echo htmlspecialchars(Site::url('admin/settings'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">All settings</a>
        </form>
    </div>
    <div class="col-md-4">
        <div class="card">
            <div class="card-body text-center">
                <h2 class="h6">Sample QR (your portal's address)</h2>
                <?php if ($portalUrl !== ''): ?>
                <object data="<?php echo htmlspecialchars(Site::url('qr'), ENT_QUOTES, 'UTF-8'); ?>?content=<?php echo urlencode($portalUrl); ?>&size=200" type="image/svg+xml" style="max-width:200px"></object>
                <p class="small text-muted mt-2 mb-0"><code class="text-break"><?php echo htmlspecialchars($portalUrl, ENT_QUOTES, 'UTF-8'); ?></code></p>
                <?php else: ?>
                <p class="small text-muted mb-0">
                    There is no sample yet, because the portal does not know its own web address.
                    A global administrator can set it at
                    <a href="<?php echo htmlspecialchars(Site::url('admin/settings/organisation'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Settings, Organisation</a>.
                </p>
                <?php endif; ?>
            </div>
        </div>
        <div class="card mt-3">
            <div class="card-body small">
                <h2 class="h6">Programmatic use</h2>
                <pre class="mb-0"><code>use Portal\Core\Qr;
$content = Qr::resolveContent($url, 'invite');
[$mime, $bytes] = array_values(Qr::generate($content));</code></pre>
            </div>
        </div>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
