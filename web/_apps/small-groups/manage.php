<?php
// Path: _apps/small-groups/manage.php
/**
 * -----------------------------------------------------------------------------
 * Small Groups — Create / Edit Group 📝
 * -----------------------------------------------------------------------------
 * Gate: manage-all (admin || groups_coordinator) for create; manage-group
 * (manage-all || active leader/co-leader) for editing an existing group.
 * Leaders may edit their own group's details but NOT its serviceTypeID,
 * isActive, or sortOrder — those three fields render disabled for a
 * non-manage-all editor (server re-enforces in save.php by omitting the
 * columns from a leader-tier UPDATE entirely — a toggle can never wipe an
 * existing link, #436 discipline).
 *
 * Location fieldset reuses the #456 shared partial with CANONICAL column
 * names — no `names` override — so it binds byte-identical to migration
 * 180's tblVenues shape.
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
use Portal\Core\Countries;
use Portal\Core\Denominations;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\SmallGroups;

require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-input.php';
require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-lookup-assets.php';
require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'place-map-agreement.php';

Auth::ensureSession();
Auth::requireLogin();

if (SmallGroups::isEnabled() === false) {
    Router::renderError(404);
    return;
}

$siteId = Site::id();
// 🚪 #739: was `App::hasRole('groups_coordinator')`. It is now the
//    `groups.manage` capability, which this organisation may point at roles of
//    its own on the Roles page. It ships pointing at `groups_coordinator` and
//    falls open for a global administrator, so this answers exactly what it
//    answered before on an installation that has never opened that page.
$isManageAll = App::isAdmin() === true || App::can(Capabilities::GROUPS_MANAGE) === true;

$groupId    = (int) ($_GET['id'] ?? 0);
$editGroup  = $groupId > 0 ? SmallGroups::getGroup($siteId, $groupId) : null;
$isCreate   = $editGroup === null;

if ($isCreate === true && $groupId > 0) {
    // ✏️ An id was posted but resolved to nothing at THIS site — 404-
    // equivalent rather than silently falling through to "create".
    Router::renderError(404);
    return;
}

if ($isCreate === true && $isManageAll === false) {
    Router::renderError(403);
    return;
}
if ($isCreate === false && SmallGroups::canManage($siteId, $groupId) === false) {
    Router::renderError(403);
    return;
}

// 🏷️ Service types — hierarchical list (attendance/record.php precedent).
$serviceTypes = [];
$db = App::db();
$stmtTypes = $db->prepare(
    'SELECT serviceTypeID, parentID, typeName FROM tblAttendanceServiceTypes '
    . 'WHERE isActive = 1 AND siteID = ? ORDER BY sortOrder, typeName'
);
if ($stmtTypes !== false) {
    $stmtTypes->bind_param('i', $siteId);
    $stmtTypes->execute();
    $result = $stmtTypes->get_result();
    while ($r = $result->fetch_assoc()) {
        $serviceTypes[] = $r;
    }
    $stmtTypes->close();
}

// 🏠 #809, D-120, D-124 — WHOSE HOME the usual meeting place is, and whether
//    THAT member agreed to a map of it. The form names the host (an active
//    member of the group, or nobody yet); only the host is offered the
//    agreement box, so a leader filling in a member's address cannot agree
//    for them. The rule for what a save does is
//    `SmallGroups::placeAgreementAfterSave()`; the shared partials only draw
//    and describe it, in the same words the listed homes use (D-123).
$viewerId    = (int) (App::user()['userID'] ?? 0);
$placeHost   = $editGroup !== null ? (int) ($editGroup['hostUserID'] ?? 0) : 0;
$placeAgreed = $editGroup !== null && (int) ($editGroup['placeMapAgreed'] ?? 0) === 1;
$placeHostName = $placeHost > 0 ? SmallGroups::personName($placeHost) : '';
$placeNotAHome = $editGroup !== null && (int) ($editGroup['notAHome'] ?? 0) === 1;
$groupMembersForHost = $editGroup !== null ? SmallGroups::membersOf($siteId, $groupId, 'active') : [];

// 🙈 #1086, D-306: the usual place is the home of a member whose account is
//    switched off. Its row arrives blanked, and a form filled from it would
//    overwrite the stored address on Save, so no address boxes are drawn at
//    all. Only somebody who asks for a different place (?newPlace=1) gets
//    empty boxes, with a warning that saving them replaces the hidden home.
$placeHidden    = ($editGroup['placeHidden'] ?? false) === true;
$replacingPlace = $placeHidden === true && (string) ($_GET['newPlace'] ?? '') === '1';
if ($replacingPlace === true) {
    $hiddenHost          = $placeHost;
    $groupMembersForHost = array_values(array_filter($groupMembersForHost, static fn (array $m): bool => (int) $m['userID'] !== $hiddenHost));
    $placeHost     = 0;
    $placeHostName = '';
    $placeAgreed   = false;
    $placeNotAHome = false;
}


// ⛪ A template offered by the organisation's denomination (D-294): a link, never
//    applied by itself. Pressing it (?template=1) fills the type and description
//    boxes of this NEW form; nothing is saved until the person saves the form.
$groupTemplate = $isCreate === true ? Denominations::groupTemplate($mysqli, $siteId) : null;
$useTemplate   = $groupTemplate !== null && (string) ($_GET['template'] ?? '') === '1';

$pageTitle   = $isCreate === true ? 'New Group' : 'Edit Group';
$pageSection = 'small-groups';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Small Groups' => Site::url('small-groups'), $pageTitle => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

$esc = static fn (mixed $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$val = static fn (string $k, string $default = ''): string => $editGroup !== null
    ? $esc((string) ($editGroup[$k] ?? $default))
    : $esc($default);
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-<?php echo $isCreate === true ? 'plus' : 'pen'; ?> me-2"></i><?php echo $esc($pageTitle); ?></h1>
    <a href="<?php echo htmlspecialchars(Site::url('small-groups'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary"><i class="fa-solid fa-arrow-left me-1"></i>Back</a>
</div>

<?php if ($groupTemplate !== null && $useTemplate === false): ?>
    <p class="small" data-group-template-offer>
        <a href="<?php echo $esc(Site::url('small-groups/manage') . '?template=1'); ?>"><i class="fa-solid fa-wand-magic-sparkles me-1"></i><?php echo $esc($groupTemplate['label']); ?></a>
        <span class="text-muted">(fills in two boxes; nothing is saved until you save the group)</span>
    </p>
<?php endif; ?>
<form method="post" action="<?php echo htmlspecialchars(Site::url('small-groups/save'), ENT_QUOTES, 'UTF-8'); ?>">
<p class="small text-muted mb-3"><span class="text-danger" aria-hidden="true">*</span> means the box must be filled in.</p>

    <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
    <input type="hidden" name="action" value="<?php echo $isCreate === true ? 'create' : 'update'; ?>">
    <?php if ($isCreate === false): ?>
        <input type="hidden" name="groupID" value="<?php echo $groupId; ?>">
    <?php endif; ?>

    <div class="card mb-4">
        <div class="card-header"><h5 class="mb-0">Identity</h5></div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-12 col-md-6">
                    <label for="groupName" class="form-label">Group name <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span></label>
                    <input type="text" name="groupName" id="groupName" class="form-control" maxlength="150" required value="<?php echo $val('groupName'); ?>">
                </div>
                <div class="col-12 col-md-3">
                    <label for="groupType" class="form-label">Type</label>
                    <input type="text" name="groupType" id="groupType" class="form-control" maxlength="50" list="groupTypeOptions" value="<?php echo $useTemplate === true ? $esc($groupTemplate['groupType']) : $val('groupType', 'small-group'); ?>">
                    <datalist id="groupTypeOptions">
                        <option value="sabbath-school">
                        <option value="small-group">
                        <option value="bible-study">
                        <option value="ministry-team">
                        <option value="other">
                    </datalist>
                </div>
                <div class="col-12 col-md-3">
                    <label for="capacity" class="form-label">Member cap <small class="text-muted">(optional)</small></label>
                    <input type="number" name="capacity" id="capacity" class="form-control" min="1" value="<?php echo $val('capacity'); ?>">
                </div>
                <div class="col-12">
                    <label for="description" class="form-label">Description <small class="text-muted">(optional)</small></label>
                    <textarea name="description" id="description" class="form-control" rows="2" maxlength="1000"><?php echo $useTemplate === true ? $esc($groupTemplate['description']) : $val('description'); ?></textarea>
                </div>
                <div class="col-12 col-md-6">
                    <label for="resourcesURL" class="form-label">Lesson / study resources link <small class="text-muted">(optional)</small></label>
                    <input type="url" name="resourcesURL" id="resourcesURL" class="form-control" maxlength="500" placeholder="https://…" value="<?php echo $val('resourcesURL'); ?>">
                </div>
                <div class="col-12 col-md-6">
                    <label for="serviceTypeID" class="form-label">Attendance service type <small class="text-muted">(optional)</small></label>
                    <select name="serviceTypeID" id="serviceTypeID" class="form-select" <?php echo $isManageAll === false ? 'disabled' : ''; ?>>
                        <option value="">— No attendance link —</option>
                        <?php
                        $topLevel = array_filter($serviceTypes, static fn ($t) => $t['parentID'] === null);
                        $selectedTypeId = $editGroup !== null ? (int) ($editGroup['serviceTypeID'] ?? 0) : 0;
                        foreach ($topLevel as $parent):
                            $pid = (int) $parent['serviceTypeID'];
                        ?>
                            <option value="<?php echo $pid; ?>" <?php echo $selectedTypeId === $pid ? 'selected' : ''; ?>>
                                <?php echo $esc($parent['typeName']); ?>
                            </option>
                            <?php
                            $children = array_filter($serviceTypes, static fn ($c) => $c['parentID'] !== null && (int) $c['parentID'] === $pid);
                            foreach ($children as $child):
                                $cid = (int) $child['serviceTypeID'];
                            ?>
                                <option value="<?php echo $cid; ?>" <?php echo $selectedTypeId === $cid ? 'selected' : ''; ?>>
                                    &nbsp;&nbsp;&nbsp;&mdash; <?php echo $esc($child['typeName']); ?>
                                </option>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($isManageAll === false): ?>
                        <input type="hidden" name="serviceTypeID_locked" value="1">
                        <small class="text-muted">Only admins/coordinators can change the attendance link.</small>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h5 class="mb-0">Meeting rhythm</h5></div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-12 col-md-3">
                    <label for="meetingDay" class="form-label">Day</label>
                    <select name="meetingDay" id="meetingDay" class="form-select">
                        <option value="">Varies</option>
                        <?php
                        $days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
                        $selDay = $editGroup !== null && $editGroup['meetingDay'] !== null ? (int) $editGroup['meetingDay'] : 0;
                        foreach ($days as $num => $name):
                        ?>
                            <option value="<?php echo $num; ?>" <?php echo $selDay === $num ? 'selected' : ''; ?>><?php echo $name; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-3">
                    <label for="meetingTime" class="form-label">Time</label>
                    <input type="time" name="meetingTime" id="meetingTime" class="form-control" value="<?php echo $val('meetingTime'); ?>">
                </div>
                <div class="col-12 col-md-3">
                    <label for="meetingFrequency" class="form-label">Frequency</label>
                    <select name="meetingFrequency" id="meetingFrequency" class="form-select">
                        <?php foreach (['weekly', 'fortnightly', 'monthly', 'adhoc'] as $freq): ?>
                            <option value="<?php echo $freq; ?>" <?php echo $val('meetingFrequency', 'weekly') === $freq ? 'selected' : ''; ?>><?php echo ucfirst($freq); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-3">
                    <label for="isOpenEnrolment" class="form-label d-block">Open enrolment</label>
                    <div class="form-check form-switch mt-2">
                        <input type="checkbox" class="form-check-input" name="isOpenEnrolment" id="isOpenEnrolment" value="1"
                               <?php echo ($editGroup !== null && (int) $editGroup['isOpenEnrolment'] === 1) ? 'checked' : ''; ?>>
                        <label class="form-check-label small" for="isOpenEnrolment">Members may request to join</label>
                    </div>
                </div>
                <div class="col-12">
                    <label for="meetingNotes" class="form-label">Meeting notes <small class="text-muted">(optional)</small></label>
                    <input type="text" name="meetingNotes" id="meetingNotes" class="form-control" maxlength="500" placeholder="e.g. Term time only, 2nd Tuesday of the month" value="<?php echo $val('meetingNotes'); ?>">
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h5 class="mb-0">Meeting location</h5></div>
        <div class="card-body">
            <div class="row g-3 mb-3">
                <div class="col-12 col-md-6">
                    <label for="locationVisibility" class="form-label">Who can see the meeting address?</label>
                    <select name="locationVisibility" id="locationVisibility" class="form-select">
                        <option value="leaders" <?php echo $val('locationVisibility', 'members') === 'leaders' ? 'selected' : ''; ?>>Leaders only</option>
                        <option value="members" <?php echo $val('locationVisibility', 'members') === 'members' ? 'selected' : ''; ?>>Group members</option>
                        <option value="site" <?php echo $val('locationVisibility', 'members') === 'site' ? 'selected' : ''; ?>>Everyone at this site</option>
                    </select>
                    <small class="text-muted">Groups meeting in a member's home should keep this at "Group members". There is no public option.</small>
                </div>
            </div>
            <?php if ($placeHidden === true && $replacingPlace === false): ?>
                <p class="portal-place-hidden"><?php echo $esc(SmallGroups::HIDDEN_PLACE_WORDS); ?></p>
                <p class="small text-secondary">It is kept, and comes back if that member's account is switched on again.
                    Saving this form leaves it as it is.</p>
                <p class="small mb-0"><a href="<?php echo $esc(Site::url('small-groups/manage') . '?id=' . $groupId . '&newPlace=1'); ?>">Use a different place</a></p>
            <?php else: ?>
            <?php if ($replacingPlace === true): ?>
                <input type="hidden" name="replaceHiddenPlace" value="1">
                <div class="alert alert-warning small">Saving a new place here replaces the home that is not shown, and
                    deletes its address for good. Leave every box below empty to keep it.</div>
            <?php endif; ?>
            <?php
            // 🔑 portal_location_input()'s `values` array is keyed by its
            // CANONICAL field names (line1/line2/city/region/postcode/
            // countryCode/lat/lng/w3w), NOT by the tblSmallGroups column
            // names — remap explicitly (venues/manage.php precedent). No
            // `names` override is passed, so the rendered <input name="">
            // attributes stay on the canonical DEFAULTS (addressLine1,
            // latitude, longitude, what3words, …) — byte-identical to the
            // tblSmallGroups columns save.php reads back from $_POST.
            $locValues = $replacingPlace === true ? [] : ($editGroup ?? []);
            portal_location_input([
                'values' => [
                    'line1'       => $locValues['addressLine1'] ?? '',
                    'line2'       => $locValues['addressLine2'] ?? '',
                    'city'        => $locValues['city'] ?? '',
                    'region'      => $locValues['region'] ?? '',
                    'postcode'    => $locValues['postcode'] ?? '',
                    'countryCode' => $locValues['countryCode'] ?? '',
                    'lat'         => $locValues['latitude'] ?? '',
                    'lng'         => $locValues['longitude'] ?? '',
                    'w3w'         => $locValues['what3words'] ?? '',
                ],
                'lookup'     => true,
                // 🏠 D-183: the host's home, unless "not anybody's home" (D-123) is ticked.
                'addressKind'                 => 'home',
                'addressKindPublicWhenTicked' => 'notAHome',
                'w3wSuggest' => true,
                // 🌍 #942: a NEW group starts on the organisation's own
                //    country, else the installation's, else nothing. An
                //    existing group shows what it holds, even when that is
                //    nothing, so correcting its name does not give it a
                //    country. It used to start every group on 'GB'.
                'countryStart' => $editGroup === null || $replacingPlace === true ? Countries::ofOrganisation($siteId) : '',
            ]); ?>

            <?php
            // 🗺️ #809, D-124 — whose home the USUAL place is, and that host's
            //    own "a map may be shown". The homes a group takes turns in
            //    (D-123) are listed on the group's page and entered one at a time.
            //    A group being CREATED has no members yet, so no host can be
            //    named until its members are added.
            portal_place_host_select([
                'canChoose' => true,
                'members'   => $groupMembersForHost,
                'hostId'    => $placeHost,
                'hostName'  => $placeHostName,
                'listedHome' => false,
                'notAHome'  => $placeNotAHome,
            ]);
            portal_place_map_agreement([
                'hostId'   => $placeHost,
                'hostName' => $placeHostName,
                'agreed'   => $placeAgreed,
                'viewerId' => $viewerId,
                'what'     => 'this meeting place',
                'listedHome' => false,
                'notAHome' => $placeNotAHome,
            ]);
            ?>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($isManageAll === true): ?>
    <div class="card mb-4">
        <div class="card-header"><h5 class="mb-0">Admin</h5></div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-12 col-md-3">
                    <label for="sortOrder" class="form-label">Sort order</label>
                    <input type="number" name="sortOrder" id="sortOrder" class="form-control" value="<?php echo $val('sortOrder', '0'); ?>">
                </div>
                <div class="col-12 col-md-3">
                    <label class="form-label d-block">Active</label>
                    <div class="form-check form-switch mt-2">
                        <input type="checkbox" class="form-check-input" name="isActive" id="isActive" value="1"
                               <?php echo ($editGroup === null || (int) $editGroup['isActive'] === 1) ? 'checked' : ''; ?>>
                        <label class="form-check-label small" for="isActive">Group is active</label>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="d-flex gap-2">
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>Save</button>
        <a href="<?php echo htmlspecialchars(Site::url('small-groups'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-secondary">Cancel</a>
    </div>
</form>

<?php
portal_location_lookup_assets(App::cspNonce());
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
