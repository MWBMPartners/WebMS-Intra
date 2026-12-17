<?php
// Path: public_html/offboarding/index.php
/**
 * Offboarding — list of recent offboarding actions (audit view).
 *
 * #518 FIX (17 September 2026): App::isAdmin() alone let an administrator
 * of ANY organisation see EVERY offboarding record on the whole
 * installation, including who offboarded whom and why, for accounts that
 * had nothing to do with their own organisation. The list is now scoped
 * to accounts that belong (or used to belong — an OFFBOARDED person's
 * membership is, by definition, usually ended) to the organisation that
 * is open, via Portal\Core\AccountGuard::memberScopeSql().
 *
 * @package   Portal\Offboarding
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/240
 */

declare(strict_types=1);

use Portal\Core\AccountGuard;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\GdprEraser;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}

$db = App::db();

// 🛡️ #518: `true` (includeEnded) is required here — an offboarded
//    person's membership row is, in the ordinary case, exactly the ENDED
//    row that offboarding itself just created. Scoping this list to only
//    ACTIVE members would hide almost every record from the very
//    organisation that made it.
[$scopeSql, $scopeTypes, $scopeValues] = AccountGuard::memberScopeSql('o.userID', true);

$rows = [];
$listSql = 'SELECT o.offboardingID, o.userID, o.effectiveDate, o.reason, o.dataDisposition, '
    . '       o.offboardedAt, o.rehiredAt, '
    . '       u.fullName, u.emailAddress, u.isActive AS accountIsActive, '
    // #982 round 12: whether the account has since been ERASED on request.
    //    An erasure can be carried out inside the undo window, and rehire.php
    //    then refuses (AccountGuard row 3a), so the list must not offer a
    //    Rehire button for such an account. The fact is
    //    GdprEraser::emptiedAccountSql(), the ONE definition AccountGuard
    //    asks too - never a second test of the tombstone here.
    . '       ' . GdprEraser::emptiedAccountSql('u') . ' AS isErased, '
    . '       b.fullName AS byName '
    . 'FROM tblOffboarding o '
    . 'JOIN tblUsers u ON u.userID = o.userID '
    . 'LEFT JOIN tblUsers b ON b.userID = o.offboardedByID '
    . ($scopeSql !== '' ? 'WHERE ' . $scopeSql . ' ' : '')
    . 'ORDER BY o.offboardedAt DESC LIMIT 100';
$stmt = $db->prepare($listSql);
if ($stmt !== false) {
    if ($scopeSql !== '') {
        $stmt->bind_param($scopeTypes, ...$scopeValues);
    }
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $rows[] = $r;
    }
    $stmt->close();
}
// 🛡️ #518: if prepare() itself fails, $rows stays empty — the same
//    "nothing to show" outcome the old $db->query() === false path gave,
//    never a page error.

$undoWindowDays = (int) (App::settings()['offboarding']['undo_window_days'] ?? 7);

// 📋 The message offboarding/do and offboarding/rehire leave for this page
//    (#982, #985). Both handlers send the administrator back HERE with their
//    answer in the session - the #518 refusal of an account outside this
//    organisation, #977's refusal of an account erased on request, an undo
//    window that has passed, a failure, and the two successes - and until
//    #982 this page printed none of them: nothing prints a flash centrally,
//    each page prints its own, so every one of those answers was lost and a
//    refused press looked exactly like a press that did nothing. Read and
//    removed in one place, so a message is shown once and never twice.
$flashMsg  = is_string($_SESSION['flash_msg'] ?? null) === true ? $_SESSION['flash_msg'] : '';
$flashType = is_string($_SESSION['flash_type'] ?? null) === true ? $_SESSION['flash_type'] : 'info';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
// The colour is one of the handlers' own words; anything else is shown as
// plain information rather than written into a class name.
if (in_array($flashType, ['success', 'danger', 'warning', 'info'], true) === false) {
    $flashType = 'info';
}

$pageTitle   = 'Offboarding';
$pageSection = 'offboarding';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Offboarding' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf = Auth::csrfToken();
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-door-open me-2 text-danger"></i>Offboarding</h1>
        <p class="text-secondary mb-0">Revoke access when a volunteer or staff member leaves. <?php echo $undoWindowDays; ?>-day undo window.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('admin/users'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm">Pick a person in Admin, Users</a>
</div>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?> alert-dismissible fade show" id="offboarding-message" role="alert">
        <?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<div class="alert alert-info small">
    To offboard somebody, open <a href="<?php echo htmlspecialchars(Site::url('admin/users'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Users</a> and press Offboard on their line. This page lists what has already been done.
</div>

<?php if (count($rows) === 0): ?>
    <div class="alert alert-secondary">No offboarding events recorded.</div>
<?php else: ?>
    <div class="card">
        <div class="card-body">
            <div class="portal-data-list">
                <?php foreach ($rows as $r):
                    $isErased = (int) ($r['isErased'] ?? 0) === 1;
                    // #1152: an account that is switched ON again is back, whatever this row says
                    // (an older return by the Active tick left the row unmarked); no Rehire for it.
                    $isBack  = (int) ($r['accountIsActive'] ?? 0) === 1;
                    $canUndo = $r['rehiredAt'] === null && $isErased === false && $isBack === false &&
                        (int) \Portal\Core\I18n::momentTimestamp((string) $r['offboardedAt']) > (time() - $undoWindowDays * 86400);
                ?>
                    <div class="row py-2 border-bottom align-items-center">
                        <div class="col-md-3">
                            <strong><?php echo htmlspecialchars((string) $r['fullName'], ENT_QUOTES, 'UTF-8'); ?></strong>
                            <br><span class="small text-muted"><?php echo htmlspecialchars((string) $r['emailAddress'], ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                        <div class="col-md-2 small">
                            <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) $r['offboardedAt'], 'j M Y'), ENT_QUOTES, 'UTF-8'); ?>
                            <br><span class="text-muted">by <?php echo htmlspecialchars((string) ($r['byName'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                        <div class="col-md-2"><span class="badge bg-light text-dark"><?php echo htmlspecialchars((string) $r['dataDisposition'], ENT_QUOTES, 'UTF-8'); ?></span></div>
                        <div class="col-md-3 small text-muted"><?php echo htmlspecialchars((string) ($r['reason'] ?? '—'), ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-md-2 text-end">
                            <?php if ($r['rehiredAt'] !== null): ?>
                                <span class="badge bg-success">Rehired</span>
                            <?php elseif ($isBack === true && $isErased === false): ?>
                                <span class="badge bg-success">Back</span>
                            <?php elseif ($isErased === true): ?>
                                <span class="small text-muted">Erased on request, so it cannot be rehired</span>
                            <?php elseif ($canUndo === true): ?>
                                <form method="post" action="<?php echo htmlspecialchars(Site::url('offboarding/rehire'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="offboardingID" value="<?php echo (int) $r['offboardingID']; ?>">
                                    <button type="submit" class="btn btn-outline-success btn-sm"
                                            data-confirm="Rehire this user? Their account becomes active again, unless it has been erased by then. The next page says how they can sign in.">Rehire</button>
                                </form>
                            <?php else: ?>
                                <span class="small text-muted">Window passed</span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
