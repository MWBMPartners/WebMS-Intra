<?php
/**
 * web/_apps/settings/_topic-access-card.php
 *
 * The "Who can change these?" card at the foot of a topic page of Settings
 * (#1240). Included by _topics.php, for administrators only. It draws the
 * card and nothing else; settings/topic-access (topic-access.php) does the
 * saving and asks every question again, because a page is never the boundary.
 *
 * Inherits $mysqli, $current, $sections, $siteId, $isRoot and $h from
 * _topics.php.
 *
 * @package Portal
 * @author  MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\InstallationSettings;
use Portal\Core\Roles;
use Portal\Core\SettingSchema;
use Portal\Core\SettingsAccess;
use Portal\Core\Site;

if ($current === 'apps') {
    // Each app has its own card, reached from the link in its section.
    return;
}

$accessCapability = SettingsAccess::CAPABILITY[$current] ?? null;
if ($accessCapability === null) {
    ?>
    <section class="card mb-4" id="who-can-change" aria-labelledby="who-can-change-title">
        <div class="card-body">
            <h3 class="h5" id="who-can-change-title"><i class="fa-solid fa-lock me-2" aria-hidden="true"></i>Who can change these?</h3>
            <p class="mb-0">Administrators only. This page cannot be handed to anybody else.</p>
        </div>
    </section>
    <?php
    return;
}

$accessInForce = Capabilities::roleKeysInForce($mysqli, $siteId, $accessCapability);
$accessPeople  = Capabilities::userHolders($mysqli, $siteId, $accessCapability);
// A global administrator may change a reservation they made themselves; an
// organisation's own administrator may not change what the installation reserved.
$accessWhyNot = $isRoot === true ? '' : Capabilities::whyNotChangeable($accessCapability, InstallationSettings::layerOrNull());

$accessQuestions = [];
foreach ($sections as $accessSection) {
    foreach (($accessSection['fields'] ?? []) as $accessField) {
        if (in_array((string) $accessField['key'], SettingSchema::delegableKeys($current), true) === true) {
            $accessQuestions[] = (string) $accessField['q'];
        }
    }
}

$accessMembers = [];
if ($accessWhyNot === '') {
    $accessNamed = array_column($accessPeople, 'userID');
    $accessStmt = $mysqli->prepare(
        'SELECT u.`userID`, u.`fullName`, u.`emailAddress` FROM `tblUsers` u '
        . 'JOIN `tblUserSites` us ON us.`userID` = u.`userID` AND us.`siteID` = ? AND us.`isActive` = 1 '
        . 'WHERE u.`isActive` = 1 ORDER BY u.`fullName`, u.`userID`'
    );
    $accessStmt->bind_param('i', $siteId);
    $accessStmt->execute();
    foreach ($accessStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $accessRow) {
        if (in_array((int) $accessRow['userID'], $accessNamed, true) === false) {
            $accessMembers[] = $accessRow;
        }
    }
    $accessStmt->close();
}
$accessRoles = Roles::forSite($mysqli, $siteId);
?>
<section class="card mb-4" id="who-can-change" aria-labelledby="who-can-change-title">
    <div class="card-body">
        <h3 class="h5" id="who-can-change-title"><i class="fa-solid fa-user-check me-2" aria-hidden="true"></i>Who can change these?</h3>
        <?php if ($accessQuestions !== []): ?>
            <p class="mb-1">Somebody you tick or add here can change these, and nothing else:</p>
            <ul class="small text-body-secondary">
                <?php foreach ($accessQuestions as $accessQuestion): ?>
                    <li><?php echo $h($accessQuestion); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($accessWhyNot !== ''): ?>
            <p class="mb-0"><i class="fa-solid fa-lock me-1" aria-hidden="true"></i><?php echo $h($accessWhyNot); ?></p>
        <?php else: ?>
            <form method="post" action="<?php echo $h(Site::url('settings/topic-access')); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $h(Auth::csrfToken()); ?>">
                <input type="hidden" name="topic" value="<?php echo $h($current); ?>">
                <?php // First submit button in the form, so pressing Enter saves and can never be taken as "Remove". ?>
                <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true">Save access</button>

                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="access-admins" checked disabled>
                    <label class="form-check-label" for="access-admins">Administrators (always)</label>
                </div>

                <fieldset class="mb-3">
                    <legend class="h6">Everybody with one of these roles</legend>
                    <?php if ($accessRoles === []): ?>
                        <p class="small text-body-secondary mb-0">There are no roles to choose yet.</p>
                    <?php endif; ?>
                    <div class="row">
                        <?php foreach ($accessRoles as $accessRole):
                            $accessKey = strtolower((string) $accessRole['roleKey']); ?>
                            <div class="col-12 col-lg-6">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="roles[]" id="access-role-<?php echo $h($accessKey); ?>"
                                           value="<?php echo $h($accessKey); ?>"<?php echo in_array($accessKey, $accessInForce, true) === true ? ' checked' : ''; ?>>
                                    <label class="form-check-label text-break" for="access-role-<?php echo $h($accessKey); ?>"><?php echo $h((string) $accessRole['roleName']); ?></label>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </fieldset>

                <h4 class="h6">These people</h4>
                <?php if ($accessPeople === []): ?>
                    <p class="small text-body-secondary">Nobody has been added by name.</p>
                <?php else: ?>
                    <ul class="list-group mb-3">
                        <?php foreach ($accessPeople as $accessPerson): ?>
                            <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <span class="text-break">
                                    <?php echo $h($accessPerson['fullName']); ?>
                                    <?php if ($accessPerson['active'] === false): ?>
                                        <span class="d-block small text-body-secondary">Not an active member at the moment, so they cannot change anything.</span>
                                    <?php endif; ?>
                                </span>
                                <button type="submit" class="btn btn-sm btn-outline-danger" name="remove" value="<?php echo (int) $accessPerson['userID']; ?>">
                                    Remove<span class="visually-hidden"> <?php echo $h($accessPerson['fullName']); ?></span>
                                </button>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <div class="mb-3">
                    <label class="form-label" for="access-add">Add a person</label>
                    <select class="form-select" id="access-add" name="add">
                        <option value="">Choose somebody</option>
                        <?php foreach ($accessMembers as $accessMember): ?>
                            <option value="<?php echo (int) $accessMember['userID']; ?>"><?php echo $h((string) $accessMember['fullName'] . ((string) ($accessMember['emailAddress'] ?? '') !== '' ? ' (' . (string) $accessMember['emailAddress'] . ')' : '')); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i>Save access</button>
            </form>
        <?php endif; ?>
    </div>
</section>
