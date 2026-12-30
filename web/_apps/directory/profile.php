<?php
// Path: public_html/directory/profile.php
/**
 * Member Directory — single profile, respecting per-field visibility.
 *
 * @package   Portal\Directory
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/261
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\GeoLocation;
use Portal\Core\Markdown;
use Portal\Core\OutsideServices;
use Portal\Core\ProfilePhoto;
use Portal\Core\Router;
use Portal\Core\Site;

// 📍 #456 Chunk B — coords display (gated + coarsened, see the `$can`
// checks below). Only the display partial is needed here — this page
// never captures input.
require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-display.php';

Auth::ensureSession();
Auth::requireLogin();

$db     = App::db();
$siteId = Site::id();
$viewer = (int) ($_SESSION['user_id'] ?? 0);
$isAdmin = App::isAdmin();
$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    header('Location: ' . Site::url('directory'));
    exit();
}

$u = null;
$stmt = $db->prepare(
    'SELECT u.userID, u.fullName, u.emailAddress AS email, u.displayBio, u.displayPhone, u.displayAddress, u.displayPhoto, u.isActive, '
    . '       u.latitude, u.longitude, u.what3words, u.visibilityCoords, '
    . '       u.visibilityName, u.visibilityRoles, u.visibilityEmail, u.visibilityPhone, u.visibilityAddress, '
    . '       u.visibilityBio, u.visibilityPhoto '
    . 'FROM tblUsers u '
    . 'INNER JOIN tblUserSites us ON us.userID = u.userID AND us.siteID = ? AND us.isActive = 1 '
    . 'WHERE u.userID = ? LIMIT 1'
);
if ($stmt !== false) {
    $stmt->bind_param('ii', $siteId, $id);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}
if ($u === null) {
    Router::renderError(404);
    exit();
}

// ⚠️ Pre-existing quirk, inherited verbatim (#456 Chunk B does NOT fix
// this): 'team' behaves exactly like 'private' for any non-owner/
// non-admin viewer — only 'members'/'public' pass below. visibilityCoords
// (added this chunk) is gated through this SAME $can() closure, so it
// inherits the identical team-as-private behaviour by construction.
$can = static function (string $level) use ($viewer, $id, $isAdmin): bool {
    if ($viewer === $id || $isAdmin === true) {
        return true;
    }
    return $level === 'members' || $level === 'public';
};

// The same answer as a number nobody has, in the portal's own page: a hidden
// profile must not be tellable from a missing one. It used to answer a bare
// "Profile is private." with a 403, which said that the person exists.
if ($can($u['visibilityName']) === false) {
    Router::renderError(404);
    exit();
}

// 📍 #456 Chunk B — coords are gated STRICTER than the address text:
// a SEPARATE $can($u['visibilityCoords']) check, independent of
// visibilityAddress (a member may share their address text while still
// keeping an exact map pin private). $isOwnerOrAdmin mirrors $can()'s own
// unconditional-pass branch — used below to decide full-precision vs.
// coarsened + W3W-suppressed display, never to bypass the gate itself.
$isOwnerOrAdmin  = ($viewer === $id || $isAdmin === true);
$hasCoords       = $u['latitude'] !== null && $u['longitude'] !== null;
$showCoordsBlock = $can($u['visibilityCoords']) === true && $hasCoords === true;

// 🛂 #778, D-072 — A MAP IS AN OUTSIDE SERVICE WITH TWO PEOPLE IN IT. Drawing
// it asks OpenStreetMap for the map squares around where this member lives,
// together with the internet address of whoever is looking. So it is drawn
// only when BOTH allow it: the member shown (the ordinary rule — the strictest
// of the installation, every organisation they belong to, and their own
// choice; off until they switch it on) AND the person looking (allowed for
// them, and not switched off). `OutsideServices::allows()` with a subject is
// the ONE place both are asked. Otherwise the location is shown as text.
//
// The tile host comes from OutsideServices too, and only after that decision:
// this page must never name it itself
// (`tools/audit-checks/check_outside_services_gated.py`).
$showMap = $showCoordsBlock === true && OutsideServices::allows(OutsideServices::MEMBER_MAP, $id) === true;

// 🗺️ Page-scoped CSP widening for OSM tiles, ONLY when a map will
// actually render (#386 precedent) — must be set BEFORE header.php.
if ($showMap === true) {
    $cspImgExtra = OutsideServices::mapTileSource();
}

$pageTitle   = $u['fullName'];
$pageSection = 'directory';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Directory' => Site::url('directory'), $u['fullName'] => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><?php echo htmlspecialchars((string) $u['fullName'], ENT_QUOTES, 'UTF-8'); ?></h1>

<div class="card">
    <div class="card-body">
        <?php
        // 📸 #798: shown only where this viewer may see it (ProfilePhoto). An
        //    administrator can remove somebody else's photo from here.
        $photoAddress = ProfilePhoto::listAddress($u, $viewer, $isAdmin);
        if ($photoAddress !== null): ?>
            <div class="mb-3">
                <img src="<?php echo htmlspecialchars($photoAddress, ENT_QUOTES, 'UTF-8'); ?>" alt="Photo of <?php echo htmlspecialchars((string) $u['fullName'], ENT_QUOTES, 'UTF-8'); ?>" width="96" height="96" class="portal-avatar portal-avatar-xl" data-member-photo="<?php echo $id; ?>">
                <?php if ($isAdmin === true && $viewer !== $id): ?>
                    <form method="post" action="<?php echo htmlspecialchars(Site::url('account/photo/save'), ENT_QUOTES, 'UTF-8'); ?>" class="mt-2">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="remove">
                        <input type="hidden" name="userID" value="<?php echo $id; ?>">
                        <button type="submit" class="btn btn-outline-danger btn-sm">Remove this photo</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($can($u['visibilityBio']) === true && trim((string) $u['displayBio']) !== ''): ?>
            <div class="portal-markdown mb-3"><?php echo Markdown::render((string) $u['displayBio'], ['allow_links' => true]); ?></div>
        <?php endif; ?>
        <dl class="row small mb-0">
            <?php if ($can($u['visibilityEmail']) === true && trim((string) $u['email']) !== ''): ?>
                <dt class="col-sm-3">Email</dt>
                <dd class="col-sm-9"><a href="mailto:<?php echo htmlspecialchars((string) $u['email'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string) $u['email'], ENT_QUOTES, 'UTF-8'); ?></a></dd>
            <?php endif; ?>
            <?php if ($can($u['visibilityPhone']) === true && trim((string) $u['displayPhone']) !== ''): ?>
                <dt class="col-sm-3">Phone</dt>
                <dd class="col-sm-9"><?php echo htmlspecialchars((string) $u['displayPhone'], ENT_QUOTES, 'UTF-8'); ?></dd>
            <?php endif; ?>
            <?php if ($can($u['visibilityAddress']) === true && trim((string) $u['displayAddress']) !== ''): ?>
                <dt class="col-sm-3">Address</dt>
                <dd class="col-sm-9"><?php echo nl2br(htmlspecialchars((string) $u['displayAddress'], ENT_QUOTES, 'UTF-8')); ?></dd>
            <?php endif; ?>
        </dl>
        <?php if ($showCoordsBlock === true): ?>
            <?php
            // 📍 #456 Chunk B — the non-owner display path: owner/admin see
            // full precision + the exact what3words; any OTHER viewer
            // permitted by the visibilityCoords tier sees the pin coarsened
            // to 3dp (~110m, GeoLocation::coarsenCoords()) with the
            // location.coords_approx badge, and NEVER the what3words value
            // (a 3m-precise W3W square cannot be meaningfully coarsened, so
            // it is suppressed entirely rather than shown next to an
            // approximate pin — see location-display.php's own coarsen
            // handling for where that suppression actually happens).
            portal_location_display([
                'lat'     => (float) $u['latitude'],
                'lng'     => (float) $u['longitude'],
                'w3w'     => $isOwnerOrAdmin === true ? $u['what3words'] : null,
                'coarsen' => $isOwnerOrAdmin === false,
                'showMap' => $showMap,
                'mapId'   => 'profileMap',
                'visible' => true,
            ]);
            if ($showMap === false) {
                // 📝 The location as TEXT (D-072). The same precision rule as
                //    the map: full for the member and administrators, coarsened
                //    to about 110 metres for anybody else.
                $shownLat = (float) $u['latitude'];
                $shownLng = (float) $u['longitude'];
                if ($isOwnerOrAdmin === false) {
                    $coarse   = GeoLocation::coarsenCoords($shownLat, $shownLng);
                    $shownLat = (float) $coarse['lat'];
                    $shownLng = (float) $coarse['lng'];
                }
                echo '<p class="mb-1 small portal-location-text">Location: '
                    . htmlspecialchars(rtrim(rtrim(number_format($shownLat, 6, '.', ''), '0'), '.') . ', '
                        . rtrim(rtrim(number_format($shownLng, 6, '.', ''), '0'), '.'), ENT_QUOTES, 'UTF-8')
                    . '</p>';
                echo '<p class="mb-1 small text-secondary">No map is shown: a map is drawn by OpenStreetMap, an outside '
                    . 'company, and appears only when both this member and you allow it. '
                    . '<a href="' . htmlspecialchars(Site::url('account/outside-services'), ENT_QUOTES, 'UTF-8') . '">Your choice</a>.</p>';
            }
            ?>
        <?php endif; ?>
        <?php if ($viewer === $id): ?>
            <a href="<?php echo htmlspecialchars(Site::url('directory/my-settings'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm mt-2">Edit my profile</a>
        <?php endif; ?>
    </div>
</div>

<?php
if ($showMap === true) {
    require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-map-assets.php';
    portal_location_map_assets(App::cspNonce());
}
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
