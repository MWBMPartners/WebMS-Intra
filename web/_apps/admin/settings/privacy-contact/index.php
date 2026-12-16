<?php
// Path: _apps/admin/settings/privacy-contact/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Who is responsible for personal data 🛡️ (#1236)
 * -----------------------------------------------------------------------------
 * A small form for the three settings the public Privacy page reads: the
 * responsible organisation (privacy.controllerName), the contact person
 * (privacy.contactPerson, see Portal\Core\PrivacyContact) and the e-mail
 * address for privacy questions (privacy.contactEmail).
 *
 * WHY IT EXISTS. The dashboard's setup checklist used to send people to the
 * general Settings page to fill these in, where nobody could tell what was
 * being asked for.
 *
 * WHO MAY CHANGE THEM. All three are installation-wide rows, and the general
 * Settings page lets only a global administrator change such a row
 * (SettingsRowRule). This page keeps that rule: any administrator may read
 * it, only a global administrator gets the Save button, and save.php asks
 * again. The boxes are filled from InstallationSettings, never the merged
 * settings, because Save writes the installation's rows (#674).
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1236
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\InstallationSettings;
use Portal\Core\PrivacyContact;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$siteId    = Site::id();
$mayChange = App::isRootAdmin();

$controllerName = (string) (InstallationSettings::value('privacy.controllerName') ?? '');
$contactEmail   = (string) (InstallationSettings::value('privacy.contactEmail') ?? '');
$storedPerson   = (string) (InstallationSettings::value(PrivacyContact::SETTING) ?? '');
$choice         = PrivacyContact::parse($storedPerson);

// An empty box starts from the organisation's own name, as a suggestion. It
// is not stored, and nothing is published, until somebody presses Save.
$nameIsSuggested = false;
$nameShown       = $controllerName;
if ($nameShown === '') {
    $orgName = trim((string) Site::branding('name'));
    if ($orgName !== '' && $orgName !== 'Portal') {
        $nameShown       = $orgName;
        $nameIsSuggested = true;
    }
}

$choices = PrivacyContact::choicesFor($mysqli, $siteId);

// Which option is selected. A choice made from another organisation on this
// installation is offered as "keep", so Save from here does not drop it.
$selected = 'none';
if ($choice['kind'] === 'name') {
    $selected = 'name';
} elseif ($choice['kind'] !== '') {
    $selected = 'keep';
    if ($choice['siteID'] === $siteId) {
        $list = $choice['kind'] === 'role' ? $choices['roles'] : $choices['users'];
        if (in_array($choice['id'], array_column($list, 'id'), true) === true) {
            $selected = $choice['kind'] . ':' . $choice['id'];
        }
    }
}
$publishedNow = PrivacyContact::publicWords($mysqli, $storedPerson);

// The open organisation may hold rows of its own (made by hand or restored);
// its Privacy page then shows those, and the person saving should know.
$differs = InstallationSettings::differsHere('privacy');
$differs = array_values(array_intersect($differs, ['privacy.controllerName', 'privacy.contactEmail', PrivacyContact::SETTING]));

$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

$h    = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$csrf = $h(Auth::csrfToken());
$off  = $mayChange === true ? '' : ' disabled';

$pageTitle   = 'Who is responsible for personal data';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Personal data contact' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $h($flashType !== '' ? $flashType : 'info'); ?>"><?php echo $h((string) $flashMsg); ?></div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-solid fa-shield-halved me-2"></i>Who is responsible for personal data</h1>
<p class="text-secondary" style="max-width: 46rem;">
    Data protection law says people should be told who holds their details and who to ask about them.
    What you save here appears on your portal's
    <a href="<?php echo $h(Site::url('privacy')); ?>" target="_blank" rel="noopener">Privacy page</a>,
    which <strong>anybody can read, without signing in</strong>.
</p>

<?php if ($mayChange === false): ?>
    <div class="alert alert-info small">
        These are shared by the whole portal, so only an administrator of the whole portal can change them.
    </div>
<?php endif; ?>
<?php if ($differs !== []): ?>
    <div class="alert alert-warning small">
        This organisation has its own value stored for part of this, so its Privacy page may show something
        different from what is in these boxes. An administrator of the whole portal can remove it on the Settings page.
    </div>
<?php endif; ?>

<form method="post" action="<?php echo $h(Site::url('admin/settings/privacy-contact/save')); ?>" style="max-width: 46rem;">
    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">

    <div class="mb-4">
        <label class="form-label fw-semibold" for="controllerName">Responsible organisation</label>
        <input type="text" class="form-control" id="controllerName" name="controllerName" maxlength="255"
               value="<?php echo $h($nameShown); ?>" aria-describedby="controllerNameHelp"<?php echo $off; ?>>
        <div class="form-text" id="controllerNameHelp">
            The organisation that decides what happens to people's details. Usually this is the church itself or
            its charity trustees, for example &ldquo;The trustees of Example Road Church&rdquo;. Use a larger body's
            name here if it, and not your church, is the one responsible.
            <?php if ($nameIsSuggested === true): ?>
                <br><strong>This has not been set yet.</strong> We have put in your organisation's name; change it if
                you need to, then press Save.
            <?php endif; ?>
        </div>
    </div>

    <div class="mb-2">
        <label class="form-label fw-semibold" for="contactPerson">Contact person <span class="fw-normal">(optional)</span></label>
        <select class="form-select" id="contactPerson" name="contactPerson" aria-describedby="contactPersonHelp"<?php echo $off; ?>>
            <option value="none" data-email=""<?php echo $selected === 'none' ? ' selected' : ''; ?>>Nobody by name: show the organisation only</option>
            <?php if ($selected === 'keep'): ?>
                <option value="keep" data-email="" selected>Keep the current choice<?php echo $publishedNow !== '' ? $h(' (' . $publishedNow . ')') : ' (nobody is shown for it at present)'; ?></option>
            <?php endif; ?>
            <?php if ($choices['roles'] !== []): ?>
                <optgroup label="Whoever holds a leadership role">
                    <?php foreach ($choices['roles'] as $role): $value = 'role:' . $role['id']; ?>
                        <option value="<?php echo $h($value); ?>" data-email="<?php echo $h($role['email']); ?>"<?php echo $selected === $value ? ' selected' : ''; ?>><?php echo $h($role['label']); ?></option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endif; ?>
            <?php if ($choices['users'] !== []): ?>
                <optgroup label="A particular person">
                    <?php foreach ($choices['users'] as $user): $value = 'user:' . $user['id']; ?>
                        <option value="<?php echo $h($value); ?>" data-email="<?php echo $h($user['email']); ?>"<?php echo $selected === $value ? ' selected' : ''; ?>><?php echo $h($user['label']); ?></option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endif; ?>
            <option value="name" data-email=""<?php echo $selected === 'name' ? ' selected' : ''; ?>>A name I will type in</option>
        </select>
        <div class="form-text" id="contactPersonHelp">
            If you choose a leadership role, the Privacy page names whoever holds it on the day, and nobody while it is
            vacant. If you choose a person, their name comes off the page by itself if they leave, their account is
            switched off or their details are erased. Please check the person is happy to be named in public.
            <?php if ($choices['roles'] === []): ?>
                You have no leadership roles yet; you can add them under
                <a href="<?php echo $h(Site::url('leadership')); ?>">Leadership</a>.
            <?php endif; ?>
        </div>
    </div>

    <div class="mb-4">
        <label class="form-label" for="contactName">Name to show, if you chose &ldquo;A name I will type in&rdquo;</label>
        <input type="text" class="form-control" id="contactName" name="contactName" maxlength="150"
               value="<?php echo $h($choice['name']); ?>" aria-describedby="contactNameHelp"<?php echo $off; ?>>
        <div class="form-text" id="contactNameHelp">
            The portal cannot tell who a typed name belongs to, so it stays on the page until you take it off here,
            even if that person asks for their details to be erased.
        </div>
    </div>

    <div class="mb-4">
        <label class="form-label fw-semibold" for="contactEmail">E-mail address shown on the Privacy page</label>
        <input type="email" class="form-control" id="contactEmail" name="contactEmail" maxlength="255"
               value="<?php echo $h($contactEmail); ?>" aria-describedby="contactEmailHelp"<?php echo $off; ?>>
        <div class="form-text" id="contactEmailHelp">
            Where people should write with questions about their details. <strong>This address is public.</strong>
            A shared address, such as privacy@ or office@ your church's domain, is better than somebody's personal one.
            It is also given to OpenStreetMap as the contact address if your portal looks up map positions there.
            Nothing is put in this box for you.
        </div>
        <div class="small mt-2 d-none" id="emailSuggestion">
            Their address is <span class="fw-semibold" id="emailSuggestionValue"></span>.
            <button type="button" class="btn btn-outline-secondary btn-sm ms-1" id="emailSuggestionUse"<?php echo $off; ?>>Put it in the box</button>
        </div>
    </div>

    <?php if ($mayChange === true): ?>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check me-1"></i>Save</button>
    <?php endif; ?>
    <a class="btn btn-outline-secondary" href="<?php echo $h(Site::url('privacy')); ?>" target="_blank" rel="noopener">View the Privacy page</a>
</form>

<script nonce="<?php echo $h(App::cspNonce()); ?>">
// Offers the chosen person's address as a suggestion. It reaches the box only
// if the administrator presses the button, and the page only if they then Save.
(function () {
    var select = document.getElementById('contactPerson');
    var wrap   = document.getElementById('emailSuggestion');
    var value  = document.getElementById('emailSuggestionValue');
    var use    = document.getElementById('emailSuggestionUse');
    function show() {
        var option = select.options[select.selectedIndex];
        var email  = option ? (option.getAttribute('data-email') || '') : '';
        value.textContent = email;
        wrap.classList.toggle('d-none', email === '' || select.disabled);
    }
    select.addEventListener('change', show);
    use.addEventListener('click', function () {
        document.getElementById('contactEmail').value = value.textContent;
    });
    show();
}());
</script>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
