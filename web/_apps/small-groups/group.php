<?php
// Path: _apps/small-groups/group.php
/**
 * -----------------------------------------------------------------------------
 * Small Groups — Group Detail 👥
 * -----------------------------------------------------------------------------
 * Read-only detail page for a single group: identity, meeting rhythm,
 * location (behind the `locationVisibility` gate — #456 shared partials,
 * no address override; its MAP only where the place's NAMED HOST agreed, or
 * the place is marked "not anybody's home" — #809, D-120, D-124, D-128),
 * the homes a group takes turns in (D-123), the next planned meeting for
 * members (D-127), roster visibility (leaders + count to everyone;
 * full names only to members/managers — membership itself is personal
 * data), recent meetings (managers only), and Join/Leave.
 *
 * @package   Portal\SmallGroups
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/150
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
// ⚠️ A class used by its SHORT name needs its `use` line in THIS file, and
//    the line only fails when it RUNS — `php -l` is happy without it (#536).
use Portal\Core\I18n;
use Portal\Core\OutsideServices;
use Portal\Core\Router;
use Portal\Core\Settings;
use Portal\Core\Site;
use Portal\Core\SmallGroups;

require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-display.php';
require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-map-assets.php';

Auth::ensureSession();
Auth::requireLogin();

if (SmallGroups::isEnabled() === false) {
    Router::renderError(404);
    return;
}

$siteId = Site::id();
$user   = App::user();
$userId = (int) ($user['userID'] ?? 0);

$groupId = (int) ($_GET['id'] ?? 0);
$group   = SmallGroups::getGroup($siteId, $groupId);
if ($group === null) {
    Router::renderError(404);
    return;
}

// 🚪 #739: was `App::hasRole('groups_coordinator')`. It is now the
//    `groups.manage` capability, which this organisation may point at roles of
//    its own on the Roles page. It ships pointing at `groups_coordinator` and
//    falls open for a global administrator, so this answers exactly what it
//    answered before on an installation that has never opened that page.
$isManageAll = App::isAdmin() === true || App::can(Capabilities::GROUPS_MANAGE) === true;
$isLeaderHere = SmallGroups::isLeader($siteId, $groupId, $userId);
$canManageHere = $isManageAll === true || $isLeaderHere === true;
$isMemberHere = SmallGroups::isMember($siteId, $groupId, $userId);

// 📍 Location visibility gate (#150 spec §6.3):
//   manage-group || (locationVisibility='members' && isMember)
//   || (locationVisibility='site') || (locationVisibility='leaders' && manage-group)
$visTier = (string) $group['locationVisibility'];
$locVisible = $canManageHere === true
    || ($visTier === 'members' && $isMemberHere === true)
    || ($visTier === 'site')
    || ($visTier === 'leaders' && $canManageHere === true);

// 🛂 #809, D-120, D-124 — A MAP OF WHERE THE GROUP MEETS IS THE HOST'S HOME. A
// small group very often meets in somebody's home, and drawing the map asks
// OpenStreetMap, an outside company, for the map squares around that place,
// together with the internet address of whoever is looking. The owner decided
// it is shown only where the place's NAMED HOST — a member of the group, chosen
// on the form (D-124) — agreed, on the same terms as a member's own home map
// (D-072): the strictest of the installation and every organisation the host
// belongs to, the host's own choice, and the viewer's own switch; and only
// while the host is still an active member of the group. A place MARKED "not
// anybody's home" (D-128, a church hall) has no host and is decided by the
// installation's, the organisation's and the viewer's own map settings alone.
// `OutsideServices::allowsMeetingPlaceMap()` is the ONE place that is decided. Otherwise the written address is still shown — to
// whoever the group's own "who can see the meeting address" allows — with no
// map.
//
// This page used to widen its page rule for the tile host itself whenever
// there was a pin, with nothing asking anybody (#809). It must never name the
// host again (`tools/audit-checks/check_outside_services_gated.py`).
$hasPin  = $locVisible === true && $group['latitude'] !== null && $group['longitude'] !== null;
$showMap = $hasPin === true
    && OutsideServices::allowsMeetingPlaceMap($siteId, $groupId, (int) ($group['hostUserID'] ?? 0), (int) ($group['placeMapAgreed'] ?? 0) === 1, (int) ($group['notAHome'] ?? 0) === 1) === true;

// 🔁 #809, D-123 — THE HOMES THE GROUP TAKES TURNS IN. Each is its OWN host's,
//    so each is decided on its own row: one host's agreement never stands for
//    another's home. The same "who can see the meeting address" gate as the
//    usual place decides whether any of them is shown at all.
$places        = $locVisible === true ? SmallGroups::placesOf($siteId, $groupId) : [];
$placeMapShown = [];
foreach ($places as $pl) {
    $plId = (int) $pl['placeID'];
    $placeMapShown[$plId] = $pl['latitude'] !== null && $pl['longitude'] !== null
        && OutsideServices::allowsMeetingPlaceMap($siteId, $groupId, (int) ($pl['hostUserID'] ?? 0), (int) ($pl['placeMapAgreed'] ?? 0) === 1, (int) ($pl['notAHome'] ?? 0) === 1) === true;
}

// 🗓️ #809, D-127 — WHERE THE GROUP MEETS NEXT, for its MEMBERS (and the people
//    who run it). A meeting dated today or later is a planned one. Somebody
//    outside the group sees nothing of it. Where it is follows the group's own
//    "who can see the meeting address" setting ($locVisible), and its map is
//    the SAME decision already made above for that place — its own host's —
//    never a looser one.
// 👥 Members and the people who run the group: they see the full roster (names
//    are personal data) and the next meeting.
$rosterFull    = $canManageHere === true || $isMemberHere === true;
$nextMeeting   = $rosterFull === true ? SmallGroups::nextMeeting($siteId, $groupId) : null;
$nextPlace     = null;
$nextPlaceGone = false;
$nextShowMap   = false;
if ($nextMeeting !== null) {
    $nextPlaceId = $nextMeeting['placeID'] !== null ? (int) $nextMeeting['placeID'] : 0;
    if ($nextPlaceId === 0) {
        $nextPlace   = $group;
        $nextShowMap = $showMap;
    } else {
        $listedPlace = SmallGroups::getPlace($siteId, $groupId, $nextPlaceId);
        if ($listedPlace !== null && (int) $listedPlace['isActive'] === 1) {
            $nextPlace   = $listedPlace;
            $nextShowMap = $placeMapShown[$nextPlaceId] ?? false;
        } else {
            $nextPlaceGone = true;
        }
    }
}
$anyMap = $showMap === true || in_array(true, $placeMapShown, true) === true;

// 🗺️ Page-scoped widening for the map squares, ONLY when a map will actually
// be drawn (#386 precedent) — must be set BEFORE header.php.
if ($anyMap === true) {
    $cspImgExtra = OutsideServices::mapTileSource();
}

// 👥 Roster — full names visible to members/managers only; everyone else
// sees leaders' names + a headcount (membership itself is personal data).
$activeMembers = SmallGroups::membersOf($siteId, $groupId, 'active');
$leaders = array_values(array_filter($activeMembers, static fn ($m) => in_array($m['memberRole'], ['leader', 'co-leader'], true)));

$recentMeetings = [];
if ($canManageHere === true) {
    $db = App::db();
    $stmt = $db->prepare(
        'SELECT meetingID, meetingDate, `placeID`, topic, visitorCount, attendanceSessionID '
        . 'FROM tblSmallGroupMeetings WHERE groupID = ? AND siteID = ? ORDER BY meetingDate DESC LIMIT 10'
    );
    if ($stmt !== false) {
        $stmt->bind_param('ii', $groupId, $siteId);
        $stmt->execute();
        $recentMeetings = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}
// Every place the group has ever listed, removed ones included, so a past
// meeting held in a removed home can say so rather than look like the usual one.
$placeNames = [];
$todayHere  = SmallGroups::todayFor($siteId);
if ($canManageHere === true) {
    foreach (SmallGroups::placesOf($siteId, $groupId, false) as $pl) {
        $placeNames[(int) $pl['placeID']] = SmallGroups::placeName($pl);
    }
}

$openEnrolmentSite = (string) Settings::get('small-groups.open_enrolment', '1');
$openEnrolmentOn   = $openEnrolmentSite === '1' || $openEnrolmentSite === 'true';
$isPendingHere = false;
if ($isMemberHere === false && $userId > 0) {
    foreach (SmallGroups::groupsFor($siteId, $userId, 'pending') as $pg) {
        if ((int) $pg['groupID'] === $groupId) {
            $isPendingHere = true;
            break;
        }
    }
}


$pageTitle   = (string) $group['groupName'];
$pageSection = 'small-groups';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Small Groups' => Site::url('small-groups'), (string) $group['groupName'] => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

$esc = static fn (mixed $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$dayNames = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-3 gap-2">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-people-group me-2"></i><?php echo $esc($group['groupName']); ?></h1>
        <span class="badge bg-secondary"><?php echo $esc(ucwords(str_replace('-', ' ', (string) $group['groupType']))); ?></span>
        <?php if ((int) $group['isActive'] === 0): ?><span class="badge bg-secondary">inactive</span><?php endif; ?>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="<?php echo htmlspecialchars(Site::url('small-groups'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-arrow-left me-1"></i>Back</a>
        <?php if ($canManageHere === true): ?>
            <a href="<?php echo htmlspecialchars(Site::url('small-groups/manage'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo $groupId; ?>" class="btn btn-outline-primary btn-sm"><i class="fa-solid fa-pen me-1"></i>Edit</a>
            <a href="<?php echo htmlspecialchars(Site::url('small-groups/members'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo $groupId; ?>" class="btn btn-outline-primary btn-sm"><i class="fa-solid fa-users-gear me-1"></i>Manage Members</a>
            <a href="<?php echo htmlspecialchars(Site::url('small-groups/meeting'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo $groupId; ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-clipboard-check me-1"></i>Record Meeting</a>
        <?php elseif ($isMemberHere === true): ?>
            <form method="post" action="<?php echo htmlspecialchars(Site::url('small-groups/join'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                <input type="hidden" name="action" value="leave">
                <input type="hidden" name="groupID" value="<?php echo $groupId; ?>">
                <button type="submit" class="btn btn-outline-danger btn-sm" data-confirm="Leave this group?">
                    <i class="fa-solid fa-arrow-right-from-bracket me-1"></i>Leave
                </button>
            </form>
        <?php elseif ($isPendingHere === true): ?>
            <span class="badge bg-warning text-dark align-self-center">Join request pending</span>
        <?php elseif ((int) $group['isOpenEnrolment'] === 1 && $openEnrolmentOn === true && (int) $group['isActive'] === 1): ?>
            <form method="post" action="<?php echo htmlspecialchars(Site::url('small-groups/join'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                <input type="hidden" name="action" value="join">
                <input type="hidden" name="groupID" value="<?php echo $groupId; ?>">
                <button type="submit" class="btn btn-success btn-sm"><i class="fa-solid fa-user-plus me-1"></i>Request to Join</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="row g-3">
    <?php if ($nextMeeting !== null): ?>
    <div class="col-12">
        <div class="card portal-next-meeting">
            <div class="card-header">Next meeting</div>
            <div class="card-body small">
                <?php
                // The date is a date on the organisation's calendar, so it is
                // read as a date in UTC and never as a moment (#777).
                $nextDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $nextMeeting['meetingDate'], new \DateTimeZone('UTC'));
                $nextTime = (string) ($nextMeeting['meetingTime'] ?? ($group['meetingTime'] ?? ''));
                ?>
                <p class="mb-1"><strong><?php echo $esc($nextDate !== false ? $nextDate->format('l j F Y') : (string) $nextMeeting['meetingDate']); ?></strong>
                    <?php if ($nextTime !== ''): ?> at <?php echo $esc(I18n::formatClockTime($nextTime)); ?><?php endif; ?></p>
                <?php if (($nextMeeting['topic'] ?? '') !== ''): ?>
                    <p class="mb-1"><?php echo $esc($nextMeeting['topic']); ?></p>
                <?php endif; ?>
                <?php if ($locVisible === false): ?>
                    <p class="text-muted mb-0 portal-next-meeting-hidden"><i class="fa-solid fa-lock me-1"></i>Where it meets is shown only to the people the group's leaders have chosen.</p>
                <?php elseif ($nextPlaceGone === true): ?>
                    <p class="text-muted mb-0">At a place no longer recorded.</p>
                <?php elseif ($nextPlace !== null && ($nextPlace['placeHidden'] ?? false) === true): ?>
                    <p class="text-muted mb-0 portal-place-hidden"><?php echo $esc(SmallGroups::HIDDEN_PLACE_WORDS); ?></p>
                <?php elseif ($nextPlace !== null): ?>
                    <?php portal_location_display([
                        'address' => [
                            'line1' => $nextPlace['addressLine1'], 'line2' => $nextPlace['addressLine2'],
                            'city' => $nextPlace['city'], 'region' => $nextPlace['region'],
                            'postcode' => $nextPlace['postcode'],
                        ],
                        'lat'     => $nextPlace['latitude'] !== null ? (float) $nextPlace['latitude'] : null,
                        'lng'     => $nextPlace['longitude'] !== null ? (float) $nextPlace['longitude'] : null,
                        'w3w'     => $nextPlace['what3words'],
                        'visible' => true,
                        'coarsen' => false,
                        'showMap' => $nextShowMap,
                        'mapId'   => 'sgNextMap',
                        'label'   => isset($nextPlace['placeID']) === true ? SmallGroups::placeName($nextPlace) : 'The usual place',
                    ]); ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header">About</div>
            <div class="card-body small">
                <?php if (($group['description'] ?? '') !== ''): ?>
                    <p><?php echo nl2br($esc($group['description'])); ?></p>
                <?php endif; ?>
                <p class="mb-1"><strong>Meets:</strong>
                    <?php
                    $meetsBits = [];
                    if ($group['meetingDay'] !== null) {
                        $meetsBits[] = $dayNames[(int) $group['meetingDay']] ?? '';
                    }
                    if ($group['meetingTime'] !== null && $group['meetingTime'] !== '') {
                        $meetsBits[] = I18n::formatClockTime((string) $group['meetingTime']);
                    }
                    echo count($meetsBits) > 0 ? $esc(implode(' at ', $meetsBits)) : 'Varies';
                    echo ' (' . $esc(ucfirst((string) $group['meetingFrequency'])) . ')';
                    ?>
                </p>
                <?php if (($group['meetingNotes'] ?? '') !== ''): ?>
                    <p class="mb-1"><strong>Notes:</strong> <?php echo $esc($group['meetingNotes']); ?></p>
                <?php endif; ?>
                <?php if (($group['resourcesURL'] ?? '') !== ''): ?>
                    <p class="mb-1">
                        <a href="<?php echo $esc($group['resourcesURL']); ?>" target="_blank" rel="noopener">
                            <i class="fa-solid fa-book-open me-1"></i>Lesson / study resources
                        </a>
                    </p>
                <?php endif; ?>

                <?php portal_location_display([
                    'address' => [
                        'line1' => $group['addressLine1'], 'line2' => $group['addressLine2'],
                        'city' => $group['city'], 'region' => $group['region'],
                        'postcode' => $group['postcode'],
                    ],
                    'lat'     => $group['latitude'] !== null ? (float) $group['latitude'] : null,
                    'lng'     => $group['longitude'] !== null ? (float) $group['longitude'] : null,
                    'w3w'     => $group['what3words'],
                    'visible' => $locVisible,
                    'coarsen' => false,
                    'showMap' => $showMap,
                    'mapId'   => 'sgMap',
                    'label'   => 'Meeting location',
                ]); ?>
                <?php if ($locVisible === true && ($group['placeHidden'] ?? false) === true): ?>
                    <p class="mb-1"><strong>Meeting location</strong></p>
                    <p class="text-muted small mb-1 portal-place-hidden"><?php echo $esc(SmallGroups::HIDDEN_PLACE_WORDS); ?></p>
                <?php endif; ?>
                <?php if ($hasPin === true && $showMap === false): ?>
                    <p class="small text-secondary mb-1 portal-place-no-map">No map is shown: a map is drawn by
                        OpenStreetMap, an outside company, and appears only when the member whose home this meeting
                        place is has agreed to it (or it is marked as not anybody's home) and you allow maps.
                        <a href="<?php echo htmlspecialchars(Site::url('account/outside-services'), ENT_QUOTES, 'UTF-8'); ?>">Your choice</a>.</p>
                <?php endif; ?>
                <?php if ($locVisible === false): ?>
                    <p class="text-muted small mb-0"><i class="fa-solid fa-lock me-1"></i>Meeting location is visible to group members only.</p>
                <?php endif; ?>

                <?php if ($places !== [] || (($canManageHere === true || $isMemberHere === true) && $locVisible === true)): ?>
                    <hr>
                    <p class="mb-1"><strong>Homes the group takes turns in</strong></p>
                    <?php if ($places === []): ?>
                        <p class="text-muted small mb-1">None listed. Add one if the group meets in different members' homes.</p>
                    <?php endif; ?>
                    <?php foreach ($places as $pl): ?>
                        <?php $plId = (int) $pl['placeID']; ?>
                        <div class="portal-group-place mb-3" data-place-id="<?php echo $plId; ?>">
                            <?php portal_location_display([
                                'address' => [
                                    'line1' => $pl['addressLine1'], 'line2' => $pl['addressLine2'],
                                    'city' => $pl['city'], 'region' => $pl['region'],
                                    'postcode' => $pl['postcode'],
                                ],
                                'lat'     => $pl['latitude'] !== null ? (float) $pl['latitude'] : null,
                                'lng'     => $pl['longitude'] !== null ? (float) $pl['longitude'] : null,
                                'w3w'     => $pl['what3words'],
                                'visible' => true,
                                'coarsen' => false,
                                'showMap' => $placeMapShown[$plId] ?? false,
                                'mapId'   => 'sgPlaceMap' . $plId,
                                'label'   => SmallGroups::placeName($pl),
                            ]); ?>
                            <?php if (($pl['placeHidden'] ?? false) === true): ?>
                                <p class="text-muted small mb-1 portal-place-hidden"><?php echo $esc(SmallGroups::HIDDEN_PLACE_WORDS); ?></p>
                            <?php endif; ?>
                            <?php if ($pl['latitude'] !== null && $pl['longitude'] !== null && ($placeMapShown[$plId] ?? false) === false): ?>
                                <p class="small text-secondary mb-1 portal-place-no-map">No map is shown: it appears only when the
                                    member whose home it is has agreed to it, or it is marked as not anybody's home,
                                    and only if you allow maps.</p>
                            <?php endif; ?>
                            <?php if ($canManageHere === true || ((int) ($pl['hostUserID'] ?? 0) === $userId && $isMemberHere === true)): ?>
                                <a class="small" href="<?php echo htmlspecialchars(Site::url('small-groups/place'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo $groupId; ?>&amp;placeID=<?php echo $plId; ?>">Edit this home</a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php if ($canManageHere === true): ?>
                        <a class="btn btn-sm btn-outline-primary" href="<?php echo htmlspecialchars(Site::url('small-groups/place'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo $groupId; ?>"><i class="fa-solid fa-house-medical me-1"></i>Add a host's home</a>
                    <?php elseif ($isMemberHere === true): ?>
                        <?php // D-125: any member may add their OWN home, as its host. ?>
                        <a class="btn btn-sm btn-outline-primary" href="<?php echo htmlspecialchars(Site::url('small-groups/place'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo $groupId; ?>"><i class="fa-solid fa-house-medical me-1"></i>Add my home</a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header">Leaders</div>
            <div class="card-body small">
                <?php if (count($leaders) === 0): ?>
                    <p class="text-muted mb-0">No leader assigned yet.</p>
                <?php else: ?>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($leaders as $ld): ?>
                            <li class="mb-1">
                                <i class="fa-solid fa-user me-1 text-muted"></i>
                                <?php echo $esc($ld['fullName']); ?>
                                <span class="badge bg-secondary ms-1"><?php echo $esc(ucwords(str_replace('-', ' ', (string) $ld['memberRole']))); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <p class="mt-3 mb-0">
                    <strong><?php echo count($activeMembers); ?></strong> active member<?php echo count($activeMembers) === 1 ? '' : 's'; ?>
                    <?php echo $group['capacity'] !== null ? ' (capacity ' . (int) $group['capacity'] . ')' : ''; ?>
                </p>
                <?php if ($rosterFull === true && count($activeMembers) > 0): ?>
                    <hr>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($activeMembers as $m): ?>
                            <li class="mb-1"><?php echo $esc($m['fullName']); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($canManageHere === true): ?>
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                Recent Meetings
                <a href="<?php echo htmlspecialchars(Site::url('small-groups/report'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo $groupId; ?>" class="btn btn-sm btn-outline-secondary">Full report</a>
            </div>
            <div class="card-body small">
                <?php if (count($recentMeetings) === 0): ?>
                    <p class="text-muted mb-0">No meetings recorded yet.</p>
                <?php else: ?>
                    <div class="portal-data-list">
                        <?php foreach ($recentMeetings as $mt): ?>
                            <div class="portal-data-row">
                                <div class="col-6 col-md-3"><?php echo $esc(date('D, j M Y', strtotime((string) $mt['meetingDate']))); ?></div>
                                <div class="col-6 col-md-3"><?php echo $esc($mt['topic'] ?? '—'); ?></div>
                                <div class="col-6 col-md-2 small text-secondary portal-meeting-place"><?php
                                    $mtPlace = $mt['placeID'] !== null ? (int) $mt['placeID'] : 0;
                                    echo $esc($mtPlace > 0 ? ($placeNames[$mtPlace] ?? 'A place no longer recorded') : 'The usual place');
                                ?></div>
                                <div class="col-6 col-md-2">
                                    <?php if ($mt['attendanceSessionID'] !== null): ?>
                                        <span class="badge bg-success">pushed</span>
                                    <?php endif; ?>
                                    <?php if (strcmp((string) $mt['meetingDate'], $todayHere) > 0): ?>
                                        <span class="badge bg-info text-dark">planned</span>
                                    <?php endif; ?>
                                </div>
                                <div class="col-6 col-md-2 text-md-end">
                                    <a href="<?php echo htmlspecialchars(Site::url('small-groups/meeting'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo $groupId; ?>&amp;meetingID=<?php echo (int) $mt['meetingID']; ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php
// The map script is loaded only when a map is drawn (the directory's shape).
if ($anyMap === true) {
    portal_location_map_assets(App::cspNonce());
}
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
