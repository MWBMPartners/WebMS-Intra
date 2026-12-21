<?php
// Path: public_html/prayer-requests/submit.php
/**
 * -----------------------------------------------------------------------------
 * Prayer Requests — Submit Form (Logged-in) 🙏
 * -----------------------------------------------------------------------------
 * Renders the prayer-request submission form for authenticated members.
 * Members can choose visibility (leadership-only or congregation feed) and
 * may opt to display their request anonymously. The POST handler lives in
 * save.php and validates + persists the row.
 *
 * @package   Portal\PrayerRequests
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.10.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\FormKeep;
use Portal\Core\Site;

// 📌 Page metadata
$pageTitle   = 'Submit Prayer Request';
$pageSection = 'prayer-requests';
$breadcrumbs = [
    'Dashboard'        => Site::url(''),
    'Prayer Requests'  => Site::url('prayer-requests'),
    'Submit'           => '',
];

// 🛡️ Require login
Auth::ensureSession();
Auth::requireLogin();

// 🚦 Feature gate
$featureEnabled      = (App::settings('prayer-requests.enabled') ?? 'true') === 'true';
$congregationEnabled = (App::settings('prayer-requests.allowCongregationFeed') ?? 'true') === 'true';
$requireModeration   = (App::settings('prayer-requests.requireModeration') ?? 'true') === 'true';

if ($featureEnabled === false) {
    header('Location: ' . Site::url('prayer-requests'), true, 302);
    exit();
}

// 💬 Read flash error from query string (set by save.php).
//    save.php sends a short fixed CODE, never words: a page that prints whatever
//    arrives in `?err=` lets anybody build a link that puts their own sentence
//    on this page (M12). Only the codes below are understood; anything else
//    prints nothing.
$errorWords = [
    'csrf'     => 'Your session check failed. Please try again.',
    'required' => 'Please fill in both the subject and the request.',
    'failed'   => 'Something went wrong and your request was not saved. Please try again.',
];
$errorCode  = isset($_GET['err']) === true && is_string($_GET['err']) === true ? $_GET['err'] : '';
$flashError = $errorWords[$errorCode] ?? '';

// 💾 What the member typed last time, if that attempt was sent back (#1263 M13).
//    Handed back ONCE, to this account in this organisation, within fifteen minutes.
$kept = FormKeep::takeNow('prayer', Site::id()) ?? [];
$keptVis = ($kept['visibility'] ?? 'leadership') === 'congregation' && $congregationEnabled === true ? 'congregation' : 'leadership';

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-pen-to-square me-2"></i>Submit a Prayer Request</h1>
    <a href="<?php echo htmlspecialchars(Site::url('prayer-requests'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">
        <i class="fa-solid fa-arrow-left me-1"></i> Back
    </a>
</div>

<?php if ($flashError !== ''): ?>
    <div class="alert alert-danger">
        <i class="fa-solid fa-circle-exclamation me-1"></i>
        <?php echo htmlspecialchars($flashError, ENT_QUOTES, 'UTF-8'); ?>
    </div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-body">
        <form method="post" action="<?php echo htmlspecialchars(Site::url('prayer-requests/save'), ENT_QUOTES, 'UTF-8'); ?>" novalidate
              data-portal-draft="prayer-<?php echo (int) Site::id(); ?>" data-portal-warn-unsaved>
<p class="small text-muted mb-3"><span class="text-danger" aria-hidden="true">*</span> means the box must be filled in.</p>

            <input type="hidden" name="csrf_token"
                   value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">

            <!-- 📝 Subject -->
            <div class="mb-3">
                <label for="subject" class="form-label">
                    Subject <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span>
                </label>
                <input type="text" class="form-control" id="subject" name="subject"
                       maxlength="255" required autofocus
                       placeholder="A short title (e.g. 'Healing for my mother')"
                       value="<?php echo htmlspecialchars((string) ($kept['subject'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
            </div>

            <!-- 📜 Body -->
            <div class="mb-3">
                <label for="body" class="form-label">
                    Request <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span>
                </label>
                <textarea class="form-control" id="body" name="body" rows="6"
                          maxlength="4000" required
                          placeholder="Share what you'd like prayer for…"><?php echo htmlspecialchars((string) ($kept['body'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                <div class="form-text">Up to 4000 characters.</div>
            </div>

            <!-- 👁️ Visibility -->
            <div class="mb-3">
                <label class="form-label d-block">Visibility</label>

                <div class="form-check">
                    <input class="form-check-input" type="radio" name="visibility"
                           id="vis-leadership" value="leadership"<?php echo $keptVis === 'leadership' ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="vis-leadership">
                        <i class="fa-solid fa-user-shield me-1"></i>
                        <strong>Leadership only</strong>
                        <div class="small text-muted">
                            Visible only to pastors/leaders for confidential prayer.
                        </div>
                    </label>
                </div>

                <?php if ($congregationEnabled === true): ?>
                    <div class="form-check mt-2">
                        <input class="form-check-input" type="radio" name="visibility"
                               id="vis-congregation" value="congregation"<?php echo $keptVis === 'congregation' ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="vis-congregation">
                            <i class="fa-solid fa-people-group me-1"></i>
                            <strong>Share with the congregation</strong>
                            <div class="small text-muted">
                                Will appear on the public prayer feed for all logged-in members.
                            </div>
                        </label>
                    </div>
                <?php endif; ?>
            </div>

            <!-- 🕶️ Anonymous toggle -->
            <div class="form-check mb-4">
                <input class="form-check-input" type="checkbox" name="isAnonymous"
                       id="isAnonymous" value="1"<?php echo ($kept['isAnonymous'] ?? '') === '1' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="isAnonymous">
                    Display my name as <strong>Anonymous</strong> on the congregation feed
                </label>
                <div class="form-text">
                    Leaders will still see who submitted the request for follow-up.
                </div>
            </div>

            <?php if ($requireModeration === true): ?>
                <div class="alert alert-info small">
                    <i class="fa-solid fa-circle-info me-1"></i>
                    Your request will be reviewed by a moderator before it goes live.
                </div>
            <?php endif; ?>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-success">
                    <i class="fa-solid fa-paper-plane me-1"></i> Submit Request
                </button>
                <a href="<?php echo htmlspecialchars(Site::url('prayer-requests'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
