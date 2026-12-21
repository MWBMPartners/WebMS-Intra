<?php
// Path: public_html/prayer-requests/index.php
/**
 * -----------------------------------------------------------------------------
 * Prayer Requests — Landing & Congregation Feed 🙏
 * -----------------------------------------------------------------------------
 * Logged-in landing page for the Prayer Requests app. Shows:
 *   • The current user's own submitted requests (any status, any visibility)
 *   • Congregation-visible active requests (if that setting is enabled)
 * Leaders / admins see additional shortcuts to the moderation queue.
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
use Portal\Core\Site;

// 📌 Page metadata
$pageTitle   = 'Prayer Requests';
$pageSection = 'prayer-requests';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Prayer Requests' => ''];

// 🛡️ Require an authenticated session
Auth::ensureSession();
Auth::requireLogin();

$siteId = Site::id();
$user   = App::user();
$userId = (int) ($user['userID'] ?? 0);
$isMod  = App::isAdmin();

// 🔎 Feature flags
$featureEnabled       = (App::settings('prayer-requests.enabled') ?? 'true') === 'true';
$congregationEnabled  = (App::settings('prayer-requests.allowCongregationFeed') ?? 'true') === 'true';
$anonymousEnabled     = (App::settings('prayer-requests.allowAnonymous') ?? 'true') === 'true';

// -----------------------------------------------------------------------------
// 📋 Fetch the current user's own requests (newest first, limit 20)
// -----------------------------------------------------------------------------
// 📊 Each list pages on its own address name (#1263 M14), so moving through one
//    does not move the other. Only a plain run of digits counts as a page.
$readPage = static function (string $name): int {
    $raw = $_GET[$name] ?? null;

    return (is_string($raw) === true && ctype_digit($raw) === true) ? min(1000000, max(1, (int) $raw)) : 1;
};
$myPerPage = 20;
$myRequests = [];
$myTotal    = 0;
$myWhere    = "WHERE siteID = ? AND submitterID = ? AND kind = 'request' ";
$stmt = $mysqli->prepare('SELECT COUNT(*) AS cnt FROM tblPrayerRequests ' . $myWhere);
if ($stmt !== false) {
    $stmt->bind_param('ii', $siteId, $userId);
    $stmt->execute();
    $myTotal = (int) ($stmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $stmt->close();
}
$myTotalPages = max(1, (int) ceil($myTotal / $myPerPage));
$myPage       = min($readPage('mypage'), $myTotalPages);
$myOffset     = ($myPage - 1) * $myPerPage;
$stmt = $mysqli->prepare(
    'SELECT requestID, subject, visibility, status, isAnonymous, '
    . 'answeredAt, createdAt '
    . 'FROM tblPrayerRequests '
    // 🛡️ kind = 'request' — Praise (#260) shares this table with kind=
    // 'praise'; without this filter a member's own praise posts would show
    // up unlabelled in their "My Requests" list.
    . $myWhere
    . 'ORDER BY createdAt DESC, requestID DESC LIMIT ? OFFSET ?'
);
if ($stmt !== false) {
    $stmt->bind_param('iiii', $siteId, $userId, $myPerPage, $myOffset);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $myRequests[] = $row;
    }
    $stmt->close();
}

// -----------------------------------------------------------------------------
// 🌿 Fetch active congregation-visible requests (if feature enabled)
// -----------------------------------------------------------------------------
$congFeed = [];
$congPerPage   = 25;
$congTotalPages = 1;
$congPage       = 1;
if ($congregationEnabled === true && $featureEnabled === true) {
    // 🛡️ kind = 'request' — keep the Praise app's posts (kind='praise')
    // off the prayer feed; they have their own listing at /praise.
    $congWhere = 'WHERE pr.siteID = ? AND pr.kind = \'request\' AND pr.visibility = \'congregation\' '
        . 'AND pr.status IN (\'active\',\'answered\') ';
    $congTotal = 0;
    $stmt = $mysqli->prepare('SELECT COUNT(*) AS cnt FROM tblPrayerRequests pr ' . $congWhere);
    if ($stmt !== false) {
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $congTotal = (int) ($stmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        $stmt->close();
    }
    $congTotalPages = max(1, (int) ceil($congTotal / $congPerPage));
    $congPage       = min($readPage('page'), $congTotalPages);
    $congOffset     = ($congPage - 1) * $congPerPage;
    $stmt = $mysqli->prepare(
        'SELECT pr.requestID, pr.subject, pr.body, pr.isAnonymous, '
        . 'pr.status, pr.answeredAt, pr.testimony, pr.createdAt, '
        . 'u.fullName AS submitterFullName '
        . 'FROM tblPrayerRequests pr '
        . 'LEFT JOIN tblUsers u ON u.userID = pr.submitterID '
        . $congWhere
        . 'ORDER BY pr.createdAt DESC, pr.requestID DESC LIMIT ? OFFSET ?'
    );
    if ($stmt !== false) {
        $stmt->bind_param('iii', $siteId, $congPerPage, $congOffset);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $congFeed[] = $row;
        }
        $stmt->close();
    }
}

// -----------------------------------------------------------------------------
// 🧮 Moderator queue counts (only if user is admin)
// -----------------------------------------------------------------------------
$pendingCount = 0;
if ($isMod === true) {
    $stmt = $mysqli->prepare(
        'SELECT COUNT(*) AS cnt FROM tblPrayerRequests '
        // 🛡️ kind = 'request' — see WHY note above; praise posts never
        // reach status='pending' in practice, but scope explicitly anyway.
        . 'WHERE siteID = ? AND kind = \'request\' AND status = \'pending\''
    );
    if ($stmt !== false) {
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $pendingCount = (int) ($row['cnt'] ?? 0);
        $stmt->close();
    }
}

// 📄 Render shared header
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

/**
 * 🎨 Helper — render a Bootstrap-coloured status badge for a request row
 */
// 🙏 The subject of a request, ready to print.
//
// WHY THIS EXISTS. `subject` and `body` became NULLABLE in migration 240 (#715),
// because an erasure request now empties what somebody said about themselves and
// a NOT NULL column cannot be emptied. A congregation-visible request stays in
// the feed below after its submitter has been erased, so this page really does
// meet a NULL — and `htmlspecialchars(null)` is a TypeError under
// `declare(strict_types=1)`, which `php -l` cannot see. The page would then
// throw mid-render and the error handler would print the footer, so the answer
// is an HTTP 200 ending in an ordinary `</html>` with the feed missing. That is
// the hardest kind of fault to notice, and this repository has had it before
// (the `(string)` cast on a numeric array key, #669).
//
// It says "Prayer request" rather than anything about removal ON PURPOSE:
// telling every member that this particular row was erased would hand them a
// fact about somebody that the erasure exists to take away.
$requestSubject = static function (?string $subject): string {
    $text = (string) $subject;
    if ($text === '') {
        return 'Prayer request';
    }
    return $text;
};

$renderStatusBadge = static function (string $status): string {
    $map = [
        'pending'  => ['warning', 'fa-hourglass-half', 'Pending'],
        'active'   => ['success', 'fa-hands-praying',  'Active'],
        'answered' => ['info',    'fa-check-double',   'Answered'],
        'archived' => ['secondary','fa-box-archive',   'Archived'],
    ];
    [$colour, $icon, $label] = $map[$status] ?? ['secondary', 'fa-circle', ucfirst($status)];
    return '<span class="badge bg-' . $colour . '"><i class="fa-solid ' . $icon . ' me-1"></i>'
        . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
};
?>

<!-- 🙏 Page header -->
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <h1 class="mb-0"><i class="fa-solid fa-hands-praying me-2"></i>Prayer Requests</h1>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($featureEnabled === true): ?>
            <a href="<?php echo htmlspecialchars(Site::url('prayer-requests/submit'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-success">
                <i class="fa-solid fa-plus me-1"></i> Submit a Request
            </a>
        <?php endif; ?>
        <?php if ($isMod === true): ?>
            <a href="<?php echo htmlspecialchars(Site::url('prayer-requests/manage'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary">
                <i class="fa-solid fa-gauge-high me-1"></i> Moderate
                <?php if ($pendingCount > 0): ?>
                    <span class="badge bg-warning text-dark ms-1"><?php echo $pendingCount; ?></span>
                <?php endif; ?>
            </a>
        <?php endif; ?>
    </div>
</div>

<?php if (isset($_GET['submitted']) === true && $_GET['submitted'] === '1'): ?>
    <div class="alert alert-success" role="status">
        <i class="fa-solid fa-circle-check me-1"></i>
        Thank you. Your prayer request has been received. A leader will review it before it is shared.
    </div>
<?php endif; ?>

<?php if ($featureEnabled === false): ?>
    <div class="alert alert-warning">
        <i class="fa-solid fa-triangle-exclamation me-1"></i>
        Prayer Requests are disabled for this site.
        <?php if ($isMod === true): ?>
            Visit <a href="<?php echo htmlspecialchars(Site::url('settings') . '?find=prayer-requests.enabled', ENT_QUOTES, 'UTF-8'); ?>" class="alert-link">Site Settings</a> to re-enable.
        <?php endif; ?>
    </div>
<?php else: ?>

    <?php if ($anonymousEnabled === true): ?>
        <div class="alert alert-info small">
            <i class="fa-solid fa-circle-info me-1"></i>
            Visitors without an account can send a request without signing in, using
            <a href="<?php echo htmlspecialchars(Site::url('prayer-requests/anonymous'), ENT_QUOTES, 'UTF-8'); ?>" class="alert-link" id="pr-anon-link">the anonymous request page</a>.
            <button type="button" class="btn btn-sm btn-outline-secondary ms-2" data-pr-copy="pr-anon-link">Copy link</button>
        </div>
    <?php endif; ?>

    <!-- 📋 My Requests -->
    <section class="mb-5">
        <h2 class="h5 mb-3"><i class="fa-solid fa-user me-2"></i>My Requests</h2>

        <?php if (count($myRequests) === 0): ?>
            <div class="alert alert-light border">
                You haven't submitted any prayer requests yet.
                <a href="<?php echo htmlspecialchars(Site::url('prayer-requests/submit'), ENT_QUOTES, 'UTF-8'); ?>" class="alert-link">Submit your first request</a>.
            </div>
        <?php else: ?>
            <div class="portal-data-list">
                <div class="portal-data-row portal-data-header d-none d-md-flex">
                    <div class="col-md-5">Subject</div>
                    <div class="col-md-2">Visibility</div>
                    <div class="col-md-2">Status</div>
                    <div class="col-md-2">Submitted</div>
                    <div class="col-md-1 text-end">View</div>
                </div>
                <?php foreach ($myRequests as $req): ?>
                    <div class="portal-data-row">
                        <div class="portal-data-cell col-12 col-md-5" data-label="Subject">
                            <strong><?php echo htmlspecialchars($requestSubject($req['subject']), ENT_QUOTES, 'UTF-8'); ?></strong>
                            <?php if ((int) $req['isAnonymous'] === 1): ?>
                                <span class="badge bg-secondary ms-1">Anon</span>
                            <?php endif; ?>
                        </div>
                        <div class="portal-data-cell col-12 col-md-2" data-label="Visibility">
                            <?php if ($req['visibility'] === 'congregation'): ?>
                                <span class="badge bg-info-subtle text-info-emphasis">
                                    <i class="fa-solid fa-people-group me-1"></i>Congregation
                                </span>
                            <?php else: ?>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis">
                                    <i class="fa-solid fa-user-shield me-1"></i>Leadership
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="portal-data-cell col-12 col-md-2" data-label="Status">
                            <?php echo $renderStatusBadge((string) $req['status']); ?>
                        </div>
                        <div class="portal-data-cell col-12 col-md-2 small text-muted" data-label="Submitted">
                            <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) $req['createdAt'], 'Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                        <div class="portal-data-cell col-12 col-md-1 text-md-end" data-label="">
                            <a href="<?php echo htmlspecialchars(Site::url('prayer-requests/view'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $req['requestID']; ?>"
                               class="btn btn-sm btn-outline-secondary" aria-label="View request">
                                <i class="fa-solid fa-eye"></i>
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php
            $paginationPage       = $myPage;
            $paginationTotalPages = $myTotalPages;
            $paginationLabel      = 'My requests';
            $paginationParam      = 'mypage';
            require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'pagination.php';
            ?>
        <?php endif; ?>
    </section>

    <!-- 🌿 Congregation feed -->
    <?php if ($congregationEnabled === true): ?>
        <section class="mb-5">
            <h2 class="h5 mb-3">
                <i class="fa-solid fa-people-group me-2"></i>Congregation Prayer Feed
            </h2>

            <?php if (count($congFeed) === 0): ?>
                <div class="alert alert-light border">
                    No congregation-visible prayer requests yet.
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($congFeed as $req): ?>
                        <?php
                        $name = (int) $req['isAnonymous'] === 1
                            ? 'Anonymous'
                            : ($req['submitterFullName'] ?? 'Anonymous');
                        $isAnswered = $req['status'] === 'answered';
                        ?>
                        <div class="col-12 col-md-6 col-lg-4">
                            <div class="card h-100 shadow-sm">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-start mb-2">
                                        <h3 class="h6 mb-0">
                                            <?php echo htmlspecialchars($requestSubject($req['subject']), ENT_QUOTES, 'UTF-8'); ?>
                                        </h3>
                                        <?php echo $renderStatusBadge((string) $req['status']); ?>
                                    </div>
                                    <p class="text-muted small mb-2">
                                        <i class="fa-solid fa-user me-1"></i>
                                        <?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8'); ?>
                                        &middot;
                                        <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) $req['createdAt'], 'Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>
                                    </p>
                                    <p class="card-text small">
                                        <?php
                                        $body = (string) $req['body'];
                                        $body = strlen($body) > 220 ? substr($body, 0, 217) . '…' : $body;
                                        echo nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'));
                                        ?>
                                    </p>
                                    <?php if ($isAnswered === true && (string) ($req['testimony'] ?? '') !== ''): ?>
                                        <div class="alert alert-success small mb-0">
                                            <i class="fa-solid fa-seedling me-1"></i>
                                            <strong>Testimony:</strong>
                                            <?php
                                            $t = (string) $req['testimony'];
                                            $t = strlen($t) > 180 ? substr($t, 0, 177) . '…' : $t;
                                            echo nl2br(htmlspecialchars($t, ENT_QUOTES, 'UTF-8'));
                                            ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="card-footer bg-transparent border-0 pt-0">
                                    <a href="<?php echo htmlspecialchars(Site::url('prayer-requests/view'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $req['requestID']; ?>"
                                       class="btn btn-sm btn-outline-secondary w-100">
                                        <i class="fa-solid fa-eye me-1"></i> View
                                    </a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php
            $paginationPage       = $congPage;
            $paginationTotalPages = $congTotalPages;
            $paginationLabel      = 'Congregation prayer feed';
            require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'pagination.php';
            ?>
        </section>
    <?php endif; ?>

<?php endif; ?>

<?php if ($anonymousEnabled === true && $featureEnabled === true): ?>
<script nonce="<?php echo htmlspecialchars(App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
// 📋 "Copy link" for the anonymous request page. Does nothing where the browser
//    has no clipboard, and the link itself is still there to copy by hand.
document.querySelectorAll('[data-pr-copy]').forEach(function (button) {
    button.addEventListener('click', function () {
        var link = document.getElementById(button.getAttribute('data-pr-copy'));
        if (link === null || !navigator.clipboard) { return; }
        navigator.clipboard.writeText(link.href).then(function () {
            button.textContent = 'Copied';
        });
    });
});
</script>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
