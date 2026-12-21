<?php
// Path: public_html/photos/index.php
/**
 * Photos — album gallery list. Filters by viewer's tier.
 *
 * @package   Portal\Photos
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/236
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Photos;
use Portal\Core\Site;

Auth::ensureSession();

$db     = App::db();
$siteId = Site::id();

$rank = Photos::userTierRank();
$rs = $db->query(
    'SELECT albumID, name, slug, description, visibility, coverPhotoID FROM tblPhotoAlbum '
    . 'WHERE siteID = ' . (int) $siteId . ' ORDER BY name'
);
$albums = [];
$albumsInTotal = 0; // every album the organisation has, seen or not, to tell "none at all" from "none you may open"
if ($rs !== false) {
    while ($r = $rs->fetch_assoc()) {
        $albumsInTotal++;
        if (Photos::tierRank((string) $r['visibility']) <= $rank || App::isAdmin() === true) {
            $albums[] = $r;
        }
    }
    $rs->free();
}

// 🕒 The viewer's OWN uploads still waiting for a moderator (M18). Own rows
//    only (uploadedByUserID is the signed-in person), this organisation only.
$myWaiting = [];
if (Auth::check() === true) {
    $meId = (int) ($_SESSION['user_id'] ?? 0);
    $w = $db->prepare(
        'SELECT photoID, originalFilename, caption FROM tblPhoto '
        . "WHERE siteID = ? AND uploadedByUserID = ? AND status = 'pending_approval' ORDER BY photoID DESC LIMIT 50"
    );
    if ($w !== false) {
        $w->bind_param('ii', $siteId, $meId);
        $w->execute();
        $myWaiting = $w->get_result()->fetch_all(MYSQLI_ASSOC);
        $w->close();
    }
}

$pageTitle   = 'Photos';
$pageSection = 'photos';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Photos' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php
// 📱 #833: the title and its buttons may WRAP onto two lines, and so may the
//    buttons themselves. On a 320px phone the title beside Upload, Moderation
//    queue and Albums made the page 351px wide, so it scrolled sideways
//    (measured in Edge, 7 November 2026). Where the row fits on one
//    line nothing moves. Where it does not, the buttons go onto a line below
//    the title instead of squeezing it onto two, and `gap-2` keeps 8px
//    between them, so a row that only just fitted before may now wrap.
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1 class="mb-0"><i class="fa-solid fa-images me-2"></i>Photos</h1>
    <div class="d-flex flex-wrap gap-2">
        <?php if (Auth::check() === true): ?>
            <a class="btn btn-outline-primary btn-sm" href="<?php echo htmlspecialchars(Site::url('photos/upload'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-upload me-1" aria-hidden="true"></i>Upload</a>
        <?php endif; ?>
        <?php if (App::isAdmin() === true): ?>
            <a class="btn btn-outline-warning btn-sm" href="<?php echo htmlspecialchars(Site::url('admin/photos/queue'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-clock me-1"></i>Moderation queue</a>
            <a class="btn btn-outline-secondary btn-sm" href="<?php echo htmlspecialchars(Site::url('admin/photos/albums'), ENT_QUOTES, 'UTF-8'); ?>">Albums</a>
        <?php endif; ?>
    </div>
</div>

<?php if (count($albums) === 0): ?>
    <div class="alert alert-info">
        <?php if ($albumsInTotal === 0): ?>
            There are no photo albums yet.
            <?php if (App::isAdmin() === true): ?>An administrator can create one from &ldquo;Albums&rdquo; above.<?php else: ?>Check back soon.<?php endif; ?>
        <?php else: ?>
            None of the photo albums are open to you at the moment. Ask a leader if you think you should see some.
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="row g-3">
        <?php foreach ($albums as $a): ?>
            <div class="col-md-4">
                <div class="card h-100">
                    <?php if ($a['coverPhotoID'] !== null): ?>
                        <a href="<?php echo htmlspecialchars(Site::url('photos/album'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $a['albumID']; ?>">
                            <img src="<?php echo htmlspecialchars(Site::url('photos/serve'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $a['coverPhotoID']; ?>" class="card-img-top" style="max-height:180px;object-fit:cover;" alt="">
                        </a>
                    <?php endif; ?>
                    <div class="card-body">
                        <h5><a href="<?php echo htmlspecialchars(Site::url('photos/album'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $a['albumID']; ?>" class="text-decoration-none"><?php echo htmlspecialchars((string) $a['name'], ENT_QUOTES, 'UTF-8'); ?></a></h5>
                        <p class="small text-muted mb-0">
                            <span class="badge bg-light text-dark"><?php echo htmlspecialchars(\Portal\Core\PlainLabels::value((string) $a['visibility']), ENT_QUOTES, 'UTF-8'); ?></span>
                        </p>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if (count($myWaiting) > 0): ?>
    <div class="card mt-4" data-my-waiting>
        <div class="card-body">
            <h2 class="h6">My photos waiting for approval</h2>
            <ul class="small mb-0">
                <?php foreach ($myWaiting as $mw): ?>
                    <li><a href="<?php echo htmlspecialchars(Site::url('photos/view'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $mw['photoID']; ?>"><?php echo htmlspecialchars((string) (($mw['caption'] ?? '') !== '' ? $mw['caption'] : $mw['originalFilename']), ENT_QUOTES, 'UTF-8'); ?></a></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
