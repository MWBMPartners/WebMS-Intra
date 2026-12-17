<?php
// Path: public_html/documents/download.php
/**
 * -----------------------------------------------------------------------------
 * Documents — Download Handler
 * -----------------------------------------------------------------------------
 * Serves a document file for download and increments the download counter.
 *
 * @package   Portal\Documents
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.8.3
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/90
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
if (Auth::check() === false) {
    Auth::requireLogin();
    return;
}

$documentId = (int) ($_GET['id'] ?? 0);
$siteId     = Site::id();

if ($documentId <= 0) {
    Router::renderError(404);
    return;
}

// 📋 Fetch document record
$stmt = $mysqli->prepare(
    'SELECT * FROM tblDocuments WHERE documentID = ? AND siteID = ? AND isPublished = 1 AND isDeleted = 0 LIMIT 1'
);
if ($stmt === false) {
    Router::renderError(500);
    return;
}
$stmt->bind_param('ii', $documentId, $siteId);
$stmt->execute();
$doc = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($doc === null) {
    Router::renderError(404);
    return;
}

// 🔗 A linked file is not stored here: count the visit and send the browser to the company's own
//    address for it. The company decides whether this member may open it; the portal does not
//    and cannot change that. The address is checked again here, whatever the table holds.
$linkStmt = $mysqli->prepare('SELECT `provider`, `webUrl` FROM `tblDocumentLinks` WHERE `documentID` = ? AND `siteID` = ? LIMIT 1');
if ($linkStmt !== false) {
    $linkStmt->bind_param('ii', $documentId, $siteId);
    $linkStmt->execute();
    $linkRow = $linkStmt->get_result()->fetch_assoc();
    $linkStmt->close();
    if ($linkRow !== null) {
        $target = \Portal\Core\LinkedFiles::acceptableLink((string) $linkRow['provider'], (string) $linkRow['webUrl']);
        if ($target === null) {
            Router::renderError(404);
            return;
        }
        $countStmt = $mysqli->prepare('UPDATE tblDocuments SET downloadCount = downloadCount + 1 WHERE documentID = ?');
        if ($countStmt !== false) {
            $countStmt->bind_param('i', $documentId);
            $countStmt->execute();
            $countStmt->close();
        }
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $target, true, 302);
        exit();
    }
}

// 📁 Resolve file path
$filePath = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'documents' . DIRECTORY_SEPARATOR . $doc['filePath'];

if (is_readable($filePath) === false) {
    Router::renderError(404);
    return;
}

// 📊 Increment download counter
$updStmt = $mysqli->prepare('UPDATE tblDocuments SET downloadCount = downloadCount + 1 WHERE documentID = ?');
if ($updStmt !== false) {
    $updStmt->bind_param('i', $documentId);
    $updStmt->execute();
    $updStmt->close();
}

// 📤 Serve file
$mimeType = $doc['mimeType'] ?? 'application/octet-stream';
$fileName = $doc['fileName'];

header('Content-Type: ' . $mimeType);
header('Content-Disposition: attachment; filename="' . addcslashes($fileName, '"') . '"');
header('Content-Length: ' . filesize($filePath));
header('Cache-Control: no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
readfile($filePath);
exit();
