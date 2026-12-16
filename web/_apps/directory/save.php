<?php
// Path: public_html/directory/save.php
/**
 * Member Directory — POST handler for own profile save.
 *
 * @package   Portal\Directory
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/261
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\GeoLocation;
use Portal\Core\Site;
use Portal\Core\What3Words;

Auth::ensureSession();
Auth::requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$db     = App::db();
$userId = (int) ($_SESSION['user_id'] ?? 0);

// The page offers two choices. A form drawn before that change may still post
// 'team' or 'public', which are stored as the choice they have always behaved as.
$validVisibility = static fn (string $v): string =>
    $v === 'members' || $v === 'public' ? 'members' : 'private';

$bio     = trim((string) ($_POST['displayBio'] ?? ''));
$phone   = trim((string) ($_POST['displayPhone'] ?? ''));
$address = trim((string) ($_POST['displayAddress'] ?? ''));
$vName    = $validVisibility((string) ($_POST['visibilityName']    ?? 'members'));
$vEmail   = $validVisibility((string) ($_POST['visibilityEmail']   ?? 'private'));
$vPhone   = $validVisibility((string) ($_POST['visibilityPhone']   ?? 'private'));
$vAddress = $validVisibility((string) ($_POST['visibilityAddress'] ?? 'private'));
$vCoords  = $validVisibility((string) ($_POST['visibilityCoords']  ?? 'private'));
$vBio     = $validVisibility((string) ($_POST['visibilityBio']     ?? 'members'));
$vRoles   = $validVisibility((string) ($_POST['visibilityRoles']   ?? 'members'));

// 📍 #456 Chunk B — member's own coordinates + what3words. Pair-or-null
// (GeoLocation::validateCoords()). A non-empty INVALID W3W value is rejected
// with a flash + the save aborted entirely — never silently drop what looks
// like a typo'd three-word address.
//
// A map position TYPED but unusable is now refused the same way (#1030). It
// used to be "silently dropped to NULL rather than fatalling the whole save",
// as this note said: the member was told their entry was saved while the
// position they had already given was WIPED. GeoLocation::positionRefusal()
// decides and words it. Both boxes empty still means "no position".
$positionRefusal = GeoLocation::positionRefusal($_POST['latitude'] ?? null, $_POST['longitude'] ?? null);
if ($positionRefusal !== null) {
    $_SESSION['flash_msg']  = $positionRefusal;
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('directory/my-settings'));
    exit();
}
$coords = GeoLocation::validateCoords($_POST['latitude'] ?? null, $_POST['longitude'] ?? null);
$latVal = $coords['lat'] ?? null;
$lngVal = $coords['lng'] ?? null;

$w3wRaw = trim((string) ($_POST['what3words'] ?? ''));
$w3w    = null;
if ($w3wRaw !== '') {
    $w3w = GeoLocation::validateW3W($w3wRaw);
    if ($w3w === null) {
        $_SESSION['flash_msg']  = t('location.w3w_invalid');
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('directory/my-settings'));
        exit();
    }
    // 🗺️ W3W dual-mode verify (contract §3 / What3Words.php save-path
    // contract): only when the API integration is configured — a failed
    // verify NEVER blocks the save (best-effort, warn only), and this
    // handler never auto-geocodes a member's address (no `geo.autoGeocode`
    // consultation anywhere in this file — coordinates here are ALWAYS
    // either hand-entered or filled by the member's own explicit "Look up
    // coordinates" click, which already returns a coordinate pair via
    // /geo/lookup before this form is even submitted).
    if (What3Words::isConfigured() === true) {
        $resolved = What3Words::convertToCoordinates($w3w);
        if ($resolved !== null) {
            if ($latVal === null && $lngVal === null) {
                $latVal = $resolved['lat'];
                $lngVal = $resolved['lng'];
            }
        } else {
            $_SESSION['flash_msg']  = t('location.w3w_unverified');
            $_SESSION['flash_type'] = 'warning';
        }
    }
}

// 🔒 #1064 round 8: the write and a re-check under the account row's lock, in
//    ONE transaction. A merge closes the duplicate account and ends its
//    sessions, but a save already on its way from the duplicate's own session
//    would wait on the merge's lock and then write the person's address,
//    position and telephone number back onto the closed account. Refused
//    instead, with nothing written. (An erasure of the surviving account
//    empties a merged-in account's personal details too, so a write that got
//    past this some other way is still reached.)
$mergedAway = false;
$db->begin_transaction();
try {
    if (\Portal\Core\AccountMerge::mergedAwayUnderLock($db, $userId) === true) {
        $mergedAway = true;
        throw new \RuntimeException('merged away');
    }
    $stmt = $db->prepare(
        'UPDATE tblUsers SET '
        . 'displayBio = ?, displayPhone = ?, displayAddress = ?, latitude = ?, longitude = ?, what3words = ?, '
        . 'visibilityName = ?, visibilityEmail = ?, visibilityPhone = ?, '
        . 'visibilityAddress = ?, visibilityCoords = ?, visibilityBio = ?, visibilityRoles = ? '
        . 'WHERE userID = ?'
    );
    if ($stmt !== false) {
        // 📍 #456 Chunk B — 10 -> 14 placeholders/vars (+lat[d], +lng[d],
        // +w3w[s], +visibilityCoords[s]). Recounted against the final SET
        // list above: bio(s) phone(s) address(s) lat(d) lng(d) w3w(s)
        // vName(s) vEmail(s) vPhone(s) vAddress(s) vCoords(s) vBio(s)
        // vRoles(s) userId(i) = 14.
        $stmt->bind_param(
            'sssddssssssssi',
            $bio, $phone, $address, $latVal, $lngVal, $w3w,
            $vName, $vEmail, $vPhone, $vAddress, $vCoords, $vBio, $vRoles,
            $userId
        );
        $stmt->execute();
        $stmt->close();
    }
    $db->commit();
    // 💬 Said only where nothing else was said already: a what3words address
    //    that could not be checked leaves its own warning above.
    if (isset($_SESSION['flash_msg']) === false) {
        $_SESSION['flash_msg']  = 'Your directory entry was saved.';
        $_SESSION['flash_type'] = 'success';
    }
} catch (\Throwable $e) {
    $db->rollback();
    if ($mergedAway === true) {
        $_SESSION['flash_msg']  = 'This account has been merged into another one, so nothing was saved here. '
            . 'Sign in with the account it was merged into.';
        $_SESSION['flash_type'] = 'danger';
    } else {
        \Portal\Core\Logger::errorPlatform('Directory', 'Warning', 'SAVE', $e->getMessage(), '');
        $_SESSION['flash_msg']  = 'Your directory entry could not be saved. Please try again.';
        $_SESSION['flash_type'] = 'danger';
    }
}

header('Location: ' . Site::url('directory/my-settings'));
exit();
