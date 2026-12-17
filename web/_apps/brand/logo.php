<?php
// Path: _apps/brand/logo.php
/**
 * -----------------------------------------------------------------------------
 * An organisation's uploaded logo, as bytes 🖼️
 * -----------------------------------------------------------------------------
 * GET /brand/logo?f=<storedName>
 *
 * Deliberately PUBLIC (tblRoutes.isProtected = 0): the sign-in page shows the
 * logo to somebody who has not signed in yet. It serves bytes only and says
 * nothing about the organisation that owns them.
 *
 * The same three checks as noticeboard/media.php, in the same order: the name
 * must have the one shape the portal stores; an organisation's row must hold
 * exactly that name as its logo now (a file that is merely lying in the
 * folder, or a logo that has been replaced, is not served); and the path on
 * disk is built from the checked name and nothing else.
 *
 * Any organisation's logo is answered, not only the current one's: Admin →
 * Organisations previews the logos of the others.
 *
 * @package   Portal\Apps\Brand
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\ByteRange;
use Portal\Core\OrganisationLogo;
use Portal\Core\Router;

$requested = $_GET['f'] ?? '';
if (is_string($requested) === false || preg_match(OrganisationLogo::NAME_PATTERN, $requested) !== 1) {
    Router::renderError(404);
    return;
}

$db   = App::db();
$stmt = $db->prepare('SELECT `logoPath` FROM `tblSites` WHERE `logoPath` = ? LIMIT 1');
if ($stmt === false) {
    Router::renderError(500);
    return;
}
$stored = OrganisationLogo::PREFIX . $requested;
$stmt->bind_param('s', $stored);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Or it is some organisation's logo for dark backgrounds. Asked second and on
// its own, because that column does not exist until migration 331 has run.
if ($row === null) {
    try {
        $darkStmt = $db->prepare('SELECT `logoDarkPath` AS `logoPath` FROM `tblSites` WHERE `logoDarkPath` = ? LIMIT 1');
        if ($darkStmt !== false) {
            $darkStmt->bind_param('s', $stored);
            $darkStmt->execute();
            $row = $darkStmt->get_result()->fetch_assoc();
            $darkStmt->close();
        }
    } catch (\mysqli_sql_exception $e) {
        $row = null;
    }
}

// The column ignores capitals when it compares, so the answer is compared
// again here, character for character.
if ($row === null || (string) $row['logoPath'] !== $stored) {
    Router::renderError(404);
    return;
}

$name     = basename((string) OrganisationLogo::nameIn((string) $row['logoPath']));
$filePath = OrganisationLogo::folder() . DIRECTORY_SEPARATOR . $name;
if ($name === '' || is_file($filePath) === false || is_readable($filePath) === false) {
    Router::renderError(404);
    return;
}

// The type comes from the extension, which the portal chose when it checked
// the file's bytes on the way in. A new upload always gets a new name, so a
// browser may keep this answer for good.
$types = array_flip(OrganisationLogo::TYPES);
header('Content-Type: ' . $types[pathinfo($name, PATHINFO_EXTENSION)]);
header('Cache-Control: public, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');
if (ByteRange::send($filePath) === false) {
    header_remove('Content-Type');
    header_remove('Cache-Control');
    Router::renderError(404);
    return;
}
exit();
