<?php
// Path: _apps/admin/sites/logos-save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Save an organisation's logos 🖼️
 * -----------------------------------------------------------------------------
 * POST handler for the logo grid (admin/sites/logos). For each cell of the grid
 * (three shapes by four looks) the form may carry a file to store, or a tick to
 * remove what is there.
 *
 * ALL OR NOTHING: every uploaded file is judged first (OrganisationLogo::
 * judgeUpload, which re-writes an SVG through SvgSanitiser and re-builds a PNG
 * through PngInspector, so what is stored is never the upload itself). If any
 * file is refused, nothing at all is saved and the reason is shown.
 *
 * Removing a shape's NORMAL logo removes that shape's other looks too: a dark,
 * colour-blind or still picture means nothing without it.
 *
 * Old files are not deleted from disk (the same reason as OrganisationLogo's
 * header: a backup from last week still names them), only unlinked from the row.
 *
 * @package   Portal\App\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\OrganisationLogo;
use Portal\Core\Site;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('admin/sites'), true, 302);
    exit();
}
if (App::isUmbrellaAdmin() === false) {
    http_response_code(403);
    echo t('error.access_denied_inline');
    exit();
}

$siteID = (int) ($_POST['siteID'] ?? 0);
$back   = Site::url('admin/sites/logos') . '?site=' . $siteID;
$refuse = static function (string $message) use ($back): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . $back, true, 302);
    exit();
};

// A form bigger than the server accepts arrives empty, token included.
if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $refuse('Those files together are too big for this server to accept. Upload fewer logos at a time, or smaller ones. Nothing was saved.');
}
if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    $refuse('Invalid or expired form token. Please try again.');
}

$db   = App::db();
$stmt = $db->prepare('SELECT `siteID` FROM `tblSites` WHERE `siteID` = ? LIMIT 1');
if ($stmt === false) {
    $refuse('The organisation could not be looked up. Nothing was saved.');
}
$stmt->bind_param('i', $siteID);
$stmt->execute();
$exists = $stmt->get_result()->fetch_assoc() !== null;
$stmt->close();
if ($exists === false) {
    $refuse('That organisation was not found.');
}

$modes   = [...Site::LOGO_MODES, Site::LOGO_STILL];
$labels  = ['normal' => 'normal', 'dark' => 'dark mode', 'cb' => 'colour-blind safe', 'still' => 'still image'];
$shapeWords = ['square' => 'Square logo', 'wide' => 'Wide logo', 'signin' => 'Sign-in logo'];

// 🔍 1. Judge every chosen file. Nothing is written yet.
$uploads = []; // "shape/mode" => judged result
$removes = []; // "shape/mode" => true
foreach (Site::LOGO_SHAPES as $shape) {
    foreach ($modes as $mode) {
        $cell = null;
        if (isset($_FILES['logo']['error'][$shape][$mode]) === true) {
            $cell = [
                'name'     => $_FILES['logo']['name'][$shape][$mode] ?? '',
                'type'     => $_FILES['logo']['type'][$shape][$mode] ?? '',
                'tmp_name' => $_FILES['logo']['tmp_name'][$shape][$mode] ?? '',
                'error'    => $_FILES['logo']['error'][$shape][$mode],
                'size'     => $_FILES['logo']['size'][$shape][$mode] ?? 0,
            ];
        }
        $chosen = OrganisationLogo::judgeUpload($cell);
        $remove = isset($_POST['remove'][$shape][$mode]) && $_POST['remove'][$shape][$mode] === '1';
        if ($chosen['chosen'] === false) {
            if ($remove === true) {
                $removes[$shape . '/' . $mode] = true;
            }
            continue;
        }
        $where = $shapeWords[$shape] . ', ' . $labels[$mode] . ': ';
        if ($chosen['why'] !== null) {
            $refuse($where . $chosen['why']);
        }
        if ($remove === true) {
            $refuse($where . 'you chose a file and also ticked Remove. Do one or the other. Nothing was saved.');
        }
        if ($mode === Site::LOGO_STILL && $chosen['animated'] === true) {
            $refuse($where . 'the still image must not move. Choose a picture that is not animated. Nothing was saved.');
        }
        $uploads[$shape . '/' . $mode] = $chosen;
    }
}
if ($uploads === [] && $removes === []) {
    $refuse('You did not choose any file or tick anything to remove, so nothing was changed.');
}

// 📋 2. What is stored now, so a dark/colour-blind/still file is refused where
//      its shape has no normal logo (neither stored nor arriving now).
$current = [];
$stmt = $db->prepare('SELECT `shape`, `mode`, `fileName`, `stillFileName` FROM `tblSiteLogos` WHERE `siteID` = ?');
if ($stmt === false) {
    $refuse('The logo table could not be read, so nothing was saved. Has the database upgrade (migration 350) been run?');
}
$stmt->bind_param('i', $siteID);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $current[$r['shape'] . '/' . $r['mode']] = $r;
}
$stmt->close();
foreach (Site::LOGO_SHAPES as $shape) {
    $normalAfter = (isset($current[$shape . '/normal']) === true && isset($removes[$shape . '/normal']) === false)
        || isset($uploads[$shape . '/normal']) === true;
    if ($normalAfter === false) {
        foreach (['dark', 'cb', Site::LOGO_STILL] as $mode) {
            if (isset($uploads[$shape . '/' . $mode]) === true) {
                $refuse($shapeWords[$shape] . ', ' . $labels[$mode] . ': upload the normal version of this logo first (it is what is shown when this version is not available). Nothing was saved.');
            }
        }
    }
}

// 💾 3. Store the files, then change the rows in one transaction.
$newFiles = []; // names written, to be taken back if the rows cannot be written
$planned  = []; // "shape/mode" => [fileName, animated, stillName]
foreach ($uploads as $key => $u) {
    $fileName = OrganisationLogo::storeBytes((string) $u['bytes'], $u['extension']);
    if ($fileName === null) {
        foreach ($newFiles as $n) {
            OrganisationLogo::discardName($n);
        }
        Logger::errorPlatform('Sites', 'Error', 'LOGO_STORE_FAILED', 'An organisation logo could not be written to the uploads folder', '');
        $refuse('A logo file could not be stored on the server, so nothing was saved. Ask whoever looks after the hosting to check that the portal can write to its _uploads folder.');
    }
    $newFiles[] = $fileName;
    $stillName = null;
    if ($u['still'] !== null) {
        $stillName = OrganisationLogo::storeBytes((string) $u['still'], 'png');
        if ($stillName !== null) {
            $newFiles[] = $stillName;
        }
    }
    $planned[$key] = [$fileName, $u['animated'] === true ? 1 : 0, $stillName];
}

$db->begin_transaction();
try {
    $up = $db->prepare(
        'INSERT INTO `tblSiteLogos` (`siteID`, `shape`, `mode`, `fileName`, `isAnimated`, `stillFileName`) VALUES (?, ?, ?, ?, ?, ?) '
        . 'ON DUPLICATE KEY UPDATE `fileName` = VALUES(`fileName`), `isAnimated` = VALUES(`isAnimated`), `stillFileName` = VALUES(`stillFileName`)'
    );
    $del = $db->prepare('DELETE FROM `tblSiteLogos` WHERE `siteID` = ? AND `shape` = ? AND `mode` = ?');
    $delShape = $db->prepare('DELETE FROM `tblSiteLogos` WHERE `siteID` = ? AND `shape` = ?');
    if ($up === false || $del === false || $delShape === false) {
        throw new \RuntimeException('prepare failed');
    }
    foreach ($planned as $key => [$fileName, $animated, $stillName]) {
        [$shape, $mode] = explode('/', $key);
        $up->bind_param('isssis', $siteID, $shape, $mode, $fileName, $animated, $stillName);
        $up->execute();
    }
    foreach ($removes as $key => $_) {
        [$shape, $mode] = explode('/', $key);
        if ($mode === 'normal') {
            // The normal logo is what the other looks fall back to: they go with it.
            $delShape->bind_param('is', $siteID, $shape);
            $delShape->execute();
        } else {
            $del->bind_param('iss', $siteID, $shape, $mode);
            $del->execute();
        }
    }
    $db->commit();
} catch (\Throwable $e) {
    $db->rollback();
    foreach ($newFiles as $n) {
        OrganisationLogo::discardName($n);
    }
    Logger::errorPlatform('Sites', 'Error', 'LOGOS_UPDATE_FAILED', 'An organisation\'s logos could not be saved', $e->getMessage());
    $refuse('The logos could not be saved, and nothing was changed. The reason has been recorded on Admin, Errors.');
}

Site::forgetLogoCache();
Logger::activity('SiteLogosUpdate', 'Changed the logos of organisation #' . $siteID . ': ' . count($planned) . ' stored, ' . count($removes) . ' removed');

$_SESSION['flash_msg']  = 'Logos saved: ' . count($planned) . ' added or replaced, ' . count($removes) . ' removed.';
$_SESSION['flash_type'] = 'success';

// ⚠️ Warn only (owner's choice, D-258): a moving logo with NO still picture is
//    accepted. For a moving PNG the portal makes a still itself (`$stillName`
//    is set); for a moving SVG it cannot, so say that a still picture is
//    advised for people whose device asks for less motion. Nothing is blocked.
$movingNoStill = [];
foreach ($planned as $key => [$fileName, $animated, $stillName]) {
    if ($animated !== 1 || $stillName !== null) {
        continue;
    }
    [$shape, $mode] = explode('/', $key, 2);
    if ($mode === Site::LOGO_STILL) {
        continue;
    }
    $stillKey  = $shape . '/' . Site::LOGO_STILL;
    $stillKept = (isset($current[$stillKey]) === true && isset($removes[$stillKey]) === false)
        || isset($planned[$stillKey]) === true;
    if ($stillKept === false) {
        $movingNoStill[$shape] = $shapeWords[$shape] ?? $shape;
    }
}
if (count($movingNoStill) > 0) {
    $_SESSION['flash_msg']  .= ' Note: the moving logo (' . implode(', ', $movingNoStill)
        . ') has no still picture. It was accepted, but we advise adding a still image so people who ask their device for less motion are not shown movement.';
    $_SESSION['flash_type']  = 'warning';
}
header('Location: ' . $back, true, 302);
exit();
