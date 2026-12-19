<?php
// Path: _apps/documents/link/recheck.php
/**
 * -----------------------------------------------------------------------------
 * Documents — check again who can open a linked file 🔗
 * -----------------------------------------------------------------------------
 * Sharing changes after a link is added, so the answer kept with it can go out
 * of date. This asks the company again, with the signed-in administrator's own
 * connection, and stores the new answer and its time. It can only work for
 * somebody whose own account can see the file (for Google, whoever picked it),
 * and says so plainly when it cannot; it never guesses. It changes nothing at
 * the company.
 *
 * @package   Portal\Documents
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\LinkedFiles;
use Portal\Core\Site;

require __DIR__ . DIRECTORY_SEPARATOR . '_gate.php';

$back = Site::url('documents');
$say  = static function (string $message, string $type) use ($back): void {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $back);
    exit();
};
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$db         = App::db();
$siteId     = Site::id();
$userId     = (int) ($_SESSION['user_id'] ?? 0);
$documentId = (int) ($_POST['documentID'] ?? 0);

$stmt = $db->prepare('SELECT `provider`, `providerItemID` FROM `tblDocumentLinks` l INNER JOIN `tblDocuments` d ON d.`documentID` = l.`documentID` WHERE l.`documentID` = ? AND l.`siteID` = ? AND d.`isDeleted` = 0 LIMIT 1');
if ($stmt === false) {
    $say('The check could not be run.', 'danger');
}
$stmt->bind_param('ii', $documentId, $siteId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();
if ($row === null || in_array($row['provider'], LinkedFiles::readyProviders(App::db(), Site::id()), true) === false) {
    $say('That link cannot be checked: it was not found, or its service is switched off.', 'warning');
}
$provider = (string) $row['provider'];
$token    = LinkedFiles::accessToken($db, $siteId, $userId, $provider);
if ($token === null) {
    $say('To check this file you need to be connected to ' . LinkedFiles::providerName($provider) . ' with the account that can see it. See My Account, Linking files.', 'warning');
}
$file = LinkedFiles::describeFile($provider, $token, (string) $row['providerItemID']);
if ($file === null) {
    $say('Your account could not see that file, so it could not be checked. Whoever added it may be able to.', 'warning');
}

$verdict = (string) $file['verdict'];
$now     = gmdate('Y-m-d H:i:s');
$upd     = $db->prepare('UPDATE `tblDocumentLinks` SET `sharingVerdict` = ?, `sharingCheckedAtUtc` = ? WHERE `documentID` = ? AND `siteID` = ?');
if ($upd !== false) {
    $upd->bind_param('ssii', $verdict, $now, $documentId, $siteId);
    $upd->execute();
    $upd->close();
}
$warning = LinkedFiles::warningFor($verdict);
$say($warning === '' ? 'Checked: anybody with the link can open it.' : 'Checked. ' . $warning, $warning === '' ? 'success' : 'warning');
