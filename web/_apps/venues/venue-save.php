<?php
// Path: _apps/venues/venue-save.php
/**
 * -----------------------------------------------------------------------------
 * Venue Bookings — Venue Save Handler 🏛️💾
 * -----------------------------------------------------------------------------
 * POST-only mutation endpoint behind `manage.php`. Actions:
 *   save          — create/update a venue. An inline "new landlord" name
 *                   (posted alongside) always wins over a picked landlordOrgID
 *                   — see 02-app-design.md §4.2 — by creating a fresh
 *                   `tblAssetOrgs` row via `AssetRegister::saveOrg()` (§3.3:
 *                   landlord CRUD is delegation, not duplication) and using
 *                   its id. On CREATE, `Venues::saveVenue()` seeds the six
 *                   default usage types — the success redirect sends the
 *                   manager straight to review them.
 *   landlord_edit — update an EXISTING landlord's contact details in place
 *                   (keeps the Assets app OFF-friendly landlord flow working
 *                   end to end without the Assets app itself).
 *   toggle        — flip a venue's isActive flag.
 *   delete        — HARD delete; admin-only (re-checked here regardless of
 *                   what the manage.php UI shows), refused by
 *                   `Venues::deleteVenue()` while bookings/invoices/
 *                   agreements still reference the venue.
 *
 * @package   Portal\Venues
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/429
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AssetRegister;
use Portal\Core\Auth;
use Portal\Core\GeoLocation;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\Venues;

Auth::ensureSession();
Auth::requireLogin();

// 🛡️ Manager gate — admins or the venue_manager role only (delete tightens
// this further to admin-only below).
if (Venues::canManage() !== true) {
    Router::renderError(403);
    return;
}

// 🔀 POST-only endpoint — a stray GET bounces back to the manage screen.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('venues/manage'));
    exit();
}

// 🔐 CSRF FIRST — before any side-effect.
if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('venues/manage'));
    exit();
}

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$action = (string) ($_POST['action'] ?? 'save');

if ($action === 'save') {
    $venueId = (int) ($_POST['venueID'] ?? 0);
    $isCreate = $venueId === 0;

    $landlordOrgId   = (int) ($_POST['landlordOrgID'] ?? 0);
    $landlordOrgName = trim((string) ($_POST['landlord_orgName'] ?? ''));

    // ⚠️ EVERY REFUSAL BELOW COMES BEFORE THE FIRST WRITE (#1030, round 2).
    //    The "new landlord" used to be CREATED here, above the what3words,
    //    position, country and time-zone refusals — each of which says the
    //    venue was not saved — so a refused venue still left a landlord row
    //    behind, and every retry of the same form added another copy
    //    (measured: a bad position with a landlord name filled in, 0 -> 1).
    //    The landlord is now created only after the last refusal, just before
    //    the venue itself is written. Keep it there: a new refusal goes ABOVE
    //    the block marked "THE FIRST WRITE".

    // 📍 #456 Chunk A — pre-validate a non-empty W3W here so a typo gets a
    // proper flash + redirect-back rather than a silent-to-null model-layer
    // drop; empty/valid values pass through untouched.
    $w3wPosted = trim((string) ($_POST['what3words'] ?? ''));
    if ($w3wPosted !== '' && GeoLocation::validateW3W($w3wPosted) === null) {
        $_SESSION['flash_msg']  = t('location.w3w_invalid');
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('venues/manage') . ($isCreate ? '' : '?edit=' . $venueId));
        exit();
    }

    // 📍 A map position typed but unusable is REFUSED with the reason (#1030),
    //    like the what3words address above. It used to be dropped: a new venue
    //    was saved with no position, and an edit WIPED the one already stored,
    //    while the page said "Venue updated.". GeoLocation::positionRefusal()
    //    is the one place that decides and words it; saveVenue() asks it again.
    $positionRefusal = GeoLocation::positionRefusal($_POST['latitude'] ?? null, $_POST['longitude'] ?? null);
    if ($positionRefusal !== null) {
        $_SESSION['flash_msg']  = $positionRefusal;
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('venues/manage') . ($isCreate ? '' : '?edit=' . $venueId));
        exit();
    }

    $data = [
        'venueName'      => (string) ($_POST['venueName'] ?? ''),
        'landlordOrgID'  => $landlordOrgId,
        'addressLine1'   => (string) ($_POST['addressLine1'] ?? ''),
        'addressLine2'   => (string) ($_POST['addressLine2'] ?? ''),
        'city'           => (string) ($_POST['city'] ?? ''),
        'region'         => (string) ($_POST['region'] ?? ''),
        'postcode'       => (string) ($_POST['postcode'] ?? ''),
        // 🌍 Passed as posted, null when NOT SENT (#935, #677): Venues::countryToStore()
        //    decides. An empty box means the organisation's own country. It used to become
        //    'GB' here, for every customer anywhere.
        'countryCode'    => $_POST['countryCode'] ?? null,
        // 🕰️ Passed as posted (#782): Venues::zoneToStore() decides, and an empty box means the
        //    organisation's own zone. It used to become "Europe/London" here.
        'timezone'       => $_POST['timezone'] ?? '',
        'caretakerName'  => (string) ($_POST['caretakerName'] ?? ''),
        'caretakerPhone' => (string) ($_POST['caretakerPhone'] ?? ''),
        'notes'          => (string) ($_POST['notes'] ?? ''),
        'latitude'       => $_POST['latitude'] ?? null,
        'longitude'      => $_POST['longitude'] ?? null,
        'what3words'     => $w3wPosted,
    ];

    // 🕰️ A zone that is not one this portal knows is REFUSED with its own reason (#782), asked
    //    of the same rule saveVenue() applies (Venues::zoneToStore()). Without this the refusal
    //    would reach the "a venue name is required" message below, which would be untrue.
    $storedZone    = null;
    $storedCountry = null;
    $existing      = null;
    if ($isCreate === false) {
        $existing      = Venues::getVenue($venueId, $siteId);
        $storedZone    = $existing !== null ? (string) ($existing['timezone'] ?? '') : null;
        $storedCountry = $existing !== null ? (string) ($existing['countryCode'] ?? '') : null;
    }
    // 🌍 A country the portal cannot use, or none at all where the organisation has none of
    //    its own, is REFUSED with its own reason (#935), asked of the same rule saveVenue()
    //    applies (Venues::countryToStore()), so the "name is required" message below is
    //    never the untrue explanation.
    if (Venues::countryToStore($data['countryCode'], $siteId, $storedCountry) === null) {
        // Two causes, two sentences: each is only ever shown for the case it describes.
        $countryTyped = is_string($data['countryCode']) === true && trim($data['countryCode']) !== '';
        $_SESSION['flash_msg']  = $countryTyped === true
            ? 'The venue was not saved: give its country as a two-letter code, such as FR or US.'
            : 'The venue was not saved: give its country as a two-letter code, such as FR or US. '
                . 'An empty box uses this organisation\'s own country, and none is set at Admin, Settings, Organisation.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('venues/manage') . ($isCreate ? '' : '?edit=' . $venueId));
        exit();
    }
    if (Venues::zoneToStore($data['timezone'], $siteId, $storedZone) === null) {
        $_SESSION['flash_msg']  = 'That time zone is not one this portal knows, so the venue was not saved. '
            . 'Choose one from the list, or leave the box empty to use this organisation\'s own time zone.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('venues/manage') . ($isCreate ? '' : '?edit=' . $venueId));
        exit();
    }

    // 📝 A venue with no name, and an edit of a venue this organisation does
    //    not have, are refused HERE, before anything is written. saveVenue()
    //    refuses both too, but only after the landlord below would already
    //    have been created, and its 0 cannot say which of them it was.
    if (trim($data['venueName']) === '') {
        $_SESSION['flash_msg']  = 'Could not save the venue — a venue name is required.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('venues/manage') . ($isCreate ? '' : '?edit=' . $venueId));
        exit();
    }
    if ($isCreate === false && $existing === null) {
        $_SESSION['flash_msg']  = 'That venue could not be found, so nothing was saved.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('venues/manage'));
        exit();
    }

    // 🏛️ A name already on this organisation's list needs a deliberate "yes, a different place"
    //    (owner's choice, 18 December 2026). Capitals are ignored, the venue being edited is
    //    not its own duplicate, and the check is made BEFORE the first write like every other
    //    refusal. Two real places with one name are allowed, once somebody has said so.
    if (($_POST['confirmDuplicateName'] ?? '') !== '1') {
        $typedName = mb_strtolower(trim($data['venueName']));
        foreach (Venues::listVenues($siteId, false) as $listedVenue) {
            if ((int) $listedVenue['venueID'] !== $venueId
                && mb_strtolower(trim((string) $listedVenue['venueName'])) === $typedName) {
                $_SESSION['flash_msg']  = 'A venue called "' . trim((string) $listedVenue['venueName'])
                    . '" is already on your list, so nothing was saved. If this is a different place with the same name, '
                    . 'type it again and tick "Yes, this is a different place with the same name".';
                $_SESSION['flash_type'] = 'warning';
                header('Location: ' . Site::url('venues/manage') . ($isCreate ? '' : '?edit=' . $venueId));
                exit();
            }
        }
    }

    // ✍️ THE FIRST WRITE. Nothing above this line writes anything.
    // 🆕 An inline "new landlord" name always wins over the picked select —
    // create the org (site-scoped, tblAssetOrgs) and use its id.
    $landlordCreated = false;
    if ($landlordOrgName !== '') {
        $newOrgId = AssetRegister::saveOrg($siteId, 0, [
            'orgName'      => $landlordOrgName,
            'contactName'  => (string) ($_POST['landlord_contactName'] ?? ''),
            'contactEmail' => (string) ($_POST['landlord_contactEmail'] ?? ''),
            'contactPhone' => (string) ($_POST['landlord_contactPhone'] ?? ''),
            'agreementRef' => (string) ($_POST['landlord_agreementRef'] ?? ''),
        ], $userId);
        if ($newOrgId === 0) {
            $_SESSION['flash_msg']  = 'Landlord name is required.';
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('venues/manage') . ($isCreate ? '' : '?edit=' . $venueId));
            exit();
        }
        $data['landlordOrgID'] = $newOrgId;
        $landlordCreated       = true;
    }

    $savedId = Venues::saveVenue($siteId, $venueId, $data, $userId);
    if ($savedId === 0) {
        // Every refusal saveVenue() makes is asked above first, so a 0 here is
        // a fault in the database rather than anything typed. Say what is TRUE:
        // a landlord created a moment ago does exist now.
        $_SESSION['flash_msg']  = 'The venue could not be saved.'
            . ($landlordCreated === true
                ? ' The new landlord "' . $landlordOrgName . '" WAS added to the list of landlords, so choose it from that list rather than typing it again.'
                : '');
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('venues/manage') . ($isCreate ? '' : '?edit=' . $venueId));
        exit();
    }

    Logger::activity('VenueSaved', ($isCreate ? 'Created' : 'Updated') . ' venue: ' . $data['venueName'], $userId > 0 ? $userId : null);

    if ($isCreate === true) {
        $_SESSION['flash_msg']  = 'Venue created — default usage types have been seeded. Review the time windows below.';
        $_SESSION['flash_type'] = 'success';
        header('Location: ' . Site::url('venues/usage-types') . '?venue=' . $savedId);
        exit();
    }

    $_SESSION['flash_msg']  = 'Venue updated.';
    $_SESSION['flash_type'] = 'success';
    header('Location: ' . Site::url('venues/manage'));
    exit();
}

if ($action === 'landlord_edit') {
    $orgId         = (int) ($_POST['orgID'] ?? 0);
    $returnVenueId = (int) ($_POST['returnVenueID'] ?? 0);

    // 🛡️ Cross-tenant probe — the org must belong to THIS site before any write.
    $chk = App::db()->prepare('SELECT 1 FROM tblAssetOrgs WHERE orgID = ? AND siteID = ? LIMIT 1');
    $orgOk = false;
    if ($chk !== false) {
        $chk->bind_param('ii', $orgId, $siteId);
        $chk->execute();
        $orgOk = $chk->get_result()->fetch_assoc() !== null;
        $chk->close();
    }

    if ($orgOk === false) {
        $_SESSION['flash_msg']  = 'Landlord organisation not found.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('venues/manage') . ($returnVenueId > 0 ? '?edit=' . $returnVenueId : ''));
        exit();
    }

    $saved = AssetRegister::saveOrg($siteId, $orgId, [
        'orgName'      => (string) ($_POST['landlord_orgName'] ?? ''),
        'contactName'  => (string) ($_POST['landlord_contactName'] ?? ''),
        'contactEmail' => (string) ($_POST['landlord_contactEmail'] ?? ''),
        'contactPhone' => (string) ($_POST['landlord_contactPhone'] ?? ''),
        'agreementRef' => (string) ($_POST['landlord_agreementRef'] ?? ''),
    ], $userId);

    $_SESSION['flash_msg']  = $saved > 0 ? 'Landlord details updated.' : 'Landlord name is required.';
    $_SESSION['flash_type'] = $saved > 0 ? 'success' : 'danger';
    header('Location: ' . Site::url('venues/manage') . ($returnVenueId > 0 ? '?edit=' . $returnVenueId : ''));
    exit();
}

if ($action === 'toggle') {
    $venueId = (int) ($_POST['venueID'] ?? 0);
    Venues::toggleVenueActive($venueId, $siteId, $userId);
    $_SESSION['flash_msg']  = 'Venue updated.';
    $_SESSION['flash_type'] = 'success';
    header('Location: ' . Site::url('venues/manage'));
    exit();
}

if ($action === 'delete') {
    // 🛡️ Hard delete is admin-only — re-checked here regardless of what the
    // calling UI shows (security item 12).
    if (App::isAdmin() !== true) {
        Router::renderError(403);
        return;
    }
    $venueId = (int) ($_POST['venueID'] ?? 0);
    $result  = Venues::deleteVenue($venueId, $siteId, $userId);
    $_SESSION['flash_msg']  = $result['ok'] === true ? 'Venue deleted.' : (string) ($result['error'] ?? 'Could not delete venue.');
    $_SESSION['flash_type'] = $result['ok'] === true ? 'success' : 'danger';
    header('Location: ' . Site::url('venues/manage'));
    exit();
}

// 🚫 Unknown action.
header('Location: ' . Site::url('venues/manage'));
exit();
