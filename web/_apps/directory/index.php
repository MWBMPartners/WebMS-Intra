<?php
// Path: public_html/directory/index.php
/**
 * Member Directory — searchable list with per-field visibility filtering.
 *
 * @package   Portal\Directory
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/261
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ProfilePhoto;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$db     = App::db();
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$isAdmin = App::isAdmin();

$q = trim((string) ($_GET['q'] ?? ''));

// 🔍 Search — name LIKE only (privacy by default). Result rows respect
//    per-field visibility at display time.
$users = [];
$sql = 'SELECT u.userID, u.fullName, u.displayBio, u.displayPhone, u.emailAddress AS email, u.displayAddress, u.displayPhoto, u.isActive, '
     . '       u.visibilityName, u.visibilityRoles, u.visibilityEmail, u.visibilityPhone, u.visibilityAddress, '
     . '       u.visibilityBio, u.visibilityPhoto '
     . 'FROM tblUsers u '
     . 'INNER JOIN tblUserSites us ON us.userID = u.userID AND us.siteID = ? AND us.isActive = 1 '
     . 'WHERE u.isActive = 1';
$types = 'i';
$params = [$siteId];
if ($q !== '') {
    $sql .= ' AND u.fullName LIKE ?';
    $types .= 's';
    $params[] = '%' . $q . '%';
}
$sql .= " AND (u.visibilityName IN ('members','public') OR u.userID = ?)";
$types .= 'i';
$params[] = $userId;
$sql .= ' ORDER BY u.fullName LIMIT 201';

$stmt = $db->prepare($sql);
if ($stmt !== false) {
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $users[] = $r;
    }
    $stmt->close();
}

// 📏 One more row than the page shows is read, only to know whether the list was
//    cut short, so the page can say so instead of quietly hiding members.
$directoryShown   = 200;
$directoryCutShort = count($users) > $directoryShown;
if ($directoryCutShort === true) {
    $users = array_slice($users, 0, $directoryShown);
}

/**
 * Returns true if the given visibility level grants the current viewer access.
 * Owner + admins always see everything.
 */
$can = function (string $level, int $ownerID) use ($userId, $isAdmin): bool {
    if ($ownerID === $userId || $isAdmin === true) {
        return true;
    }
    return $level === 'members' || $level === 'public';
};

$pageTitle   = 'Member Directory';
$pageSection = 'directory';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Directory' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-address-book me-2"></i>Member Directory</h1>
        <p class="text-secondary mb-0">Find members and their roles. You control what others see about you.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('directory/my-settings'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm">My profile</a>
</div>

<form method="get" class="mb-3">
    <div class="input-group">
        <input type="search" name="q" class="form-control" placeholder="Search by name…" aria-label="Search by name" value="<?php echo htmlspecialchars($q, ENT_QUOTES, 'UTF-8'); ?>">
        <button type="submit" class="btn btn-primary" aria-label="Search"><i class="fa-solid fa-magnifying-glass"></i></button>
    </div>
</form>

<?php if (count($users) === 0): ?>
    <div class="alert alert-info"><?php echo $q === '' ? 'No members are listed in the directory yet.' : 'No members match that search. Try part of a name.'; ?></div>
<?php else: ?>
    <div class="row g-3">
        <?php foreach ($users as $u):
            $uid = (int) $u['userID'];
        ?>
            <div class="col-md-4">
                <div class="card h-100">
                    <div class="card-body">
                        <?php
                        // 📸 #798: only where this viewer may see it (ProfilePhoto).
                        $photoAddress = ProfilePhoto::listAddress($u, $userId, $isAdmin);
                        if ($photoAddress !== null): ?>
                            <img src="<?php echo htmlspecialchars($photoAddress, ENT_QUOTES, 'UTF-8'); ?>" alt="" width="64" height="64" loading="lazy" class="portal-avatar portal-avatar-lg mb-2" data-member-photo="<?php echo $uid; ?>">
                        <?php endif; ?>
                        <h2 class="h6 mb-1">
                            <a href="<?php echo htmlspecialchars(Site::url('directory/profile'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo $uid; ?>" class="text-decoration-none">
                                <?php echo htmlspecialchars((string) $u['fullName'], ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                        </h2>
                        <?php if ($can($u['visibilityEmail'], $uid) === true && trim((string) $u['email']) !== ''): ?>
                            <p class="small text-muted mb-1 text-break"><i class="fa-solid fa-envelope me-1" aria-hidden="true"></i><a href="mailto:<?php echo htmlspecialchars((string) $u['email'], ENT_QUOTES, 'UTF-8'); ?>" class="text-reset"><?php echo htmlspecialchars((string) $u['email'], ENT_QUOTES, 'UTF-8'); ?></a></p>
                        <?php endif; ?>
                        <?php if ($can($u['visibilityPhone'], $uid) === true && trim((string) $u['displayPhone']) !== ''): ?>
                            <p class="small text-muted mb-1 text-break"><i class="fa-solid fa-phone me-1" aria-hidden="true"></i><?php
                                // 📞 Link only digits and a leading +, so spaces, brackets or letters typed into the number cannot make a broken link.
                                $dialable = preg_replace('/(?!^\+)[^0-9]/', '', trim((string) $u['displayPhone']));
                                if (is_string($dialable) === true && strlen($dialable) >= 5): ?><a href="tel:<?php echo htmlspecialchars($dialable, ENT_QUOTES, 'UTF-8'); ?>" class="text-reset"><?php echo htmlspecialchars((string) $u['displayPhone'], ENT_QUOTES, 'UTF-8'); ?></a><?php else: echo htmlspecialchars((string) $u['displayPhone'], ENT_QUOTES, 'UTF-8'); endif; ?></p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php if ($directoryCutShort === true): ?>
        <p class="small text-muted mt-3">Showing the first <?php echo (int) $directoryShown; ?> members. Search by name to narrow the list.</p>
    <?php endif; ?>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
