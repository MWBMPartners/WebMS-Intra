<?php
// Path: public_html/visitors/new.php
/**
 * Visitor Tracking — manual capture form (admin / coordinator).
 *
 * @package   Portal\Visitors
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/258
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

// 🛡️ Role gate (#1151, D-017). A first-time visitor's name, e-mail address and
//    telephone number are personal details, so being signed in is not enough:
//    an administrator, or whoever this organisation has pointed "Follow up
//    first-time visitors" at. It ships pointing at `visitor_coordinator`, the
//    role the app already names for this work. Every page and handler here
//    asks the same question.
if (App::isAdmin() === false && App::can(Capabilities::VISITORS_FOLLOW_UP) === false) {
    http_response_code(403);
    exit('This area is restricted to the visitor follow-up team.');
}

$db     = App::db();
$siteId = Site::id();

// 👥 Who a visitor can be assigned to: the people who hold "Follow up
//    first-time visitors" here, whichever role the organisation has pointed
//    that at. visitors/save.php accepts only the same people. This used to
//    read the role key in `visitors.coordinator_role`, which stopped matching
//    the permission the moment an organisation re-pointed it (D-017).
$coords = Capabilities::holders($db, $siteId, Capabilities::VISITORS_FOLLOW_UP);
$visitorFlash = $_SESSION['visitor_flash'] ?? '';
unset($_SESSION['visitor_flash']);

$pageTitle   = 'Add visitor';
$pageSection = 'visitors';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Visitors' => Site::url('visitors'), 'Add' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf = Auth::csrfToken();
?>

<h1 class="mb-3"><i class="fa-solid fa-user-plus me-2"></i>Add visitor</h1>

<?php if (is_string($visitorFlash) === true && $visitorFlash !== ''): ?>
    <div class="alert alert-danger" role="alert"><?php echo htmlspecialchars($visitorFlash, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="post" action="<?php echo htmlspecialchars(Site::url('visitors/save'), ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="row g-2">
                <div class="col-md-6"><label class="form-label">Full name</label><input type="text" name="fullName" class="form-control" required maxlength="255"></div>
                <div class="col-md-6"><label class="form-label">Email</label><input type="email" name="email" class="form-control" maxlength="255"></div>
                <div class="col-md-6"><label class="form-label">Phone</label><input type="tel" name="phone" class="form-control" maxlength="50"></div>
                <div class="col-md-6">
                    <label class="form-label">Source</label>
                    <select name="source" class="form-select">
                        <option value="in-person">In-person (Sabbath morning, etc.)</option>
                        <option value="referral">Referral</option>
                        <option value="website">Website</option>
                        <option value="other">Other</option>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Assign to (follow-up coordinator)</label>
                    <select name="assignedToID" class="form-select">
                        <option value="">— Unassigned —</option>
                        <?php foreach ($coords as $c): ?>
                            <option value="<?php echo (int) $c['userID']; ?>"><?php echo htmlspecialchars((string) $c['fullName'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-label">Notes (markdown supported)</label>
                    <textarea name="notes" class="form-control" rows="3" placeholder="Anything notable from the encounter…"></textarea>
                </div>
            </div>
            <div class="mt-3">
                <button type="submit" class="btn btn-primary">Save visitor</button>
                <a href="<?php echo htmlspecialchars(Site::url('visitors'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
