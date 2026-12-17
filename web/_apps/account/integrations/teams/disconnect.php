<?php
// Path: _apps/account/integrations/teams/disconnect.php
/**
 * Disconnect MY OWN Microsoft account. Deletes my connection in this
 * organisation; the database removes the Teams links on the events I created
 * through it (`fk_tm_account`, ON DELETE CASCADE). It does not, and cannot,
 * delete the meetings from Microsoft Teams: that is said on the page.
 *
 * Nobody can disconnect another person's account here.
 *
 * @package   Portal\Account
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

$gone = 0;
$stmt = $mysqli->prepare('DELETE FROM `tblTeamsAccount` WHERE `siteID` = ? AND `userID` = ?');
if ($stmt !== false) {
    $stmt->bind_param('ii', $siteId, $userId);
    $stmt->execute();
    $gone = $stmt->affected_rows;
    $stmt->close();
}

if ($gone > 0) {
    Logger::activity('TeamsAccountDisconnected', 'Disconnected a Microsoft account from Teams meetings', $userId);
    $_SESSION['flash_msg']  = 'Your Microsoft account is disconnected. The meetings themselves are still in your Teams calendar; delete them there if you no longer need them.';
    $_SESSION['flash_type'] = 'success';
} else {
    $_SESSION['flash_msg']  = 'No Microsoft account was connected.';
    $_SESSION['flash_type'] = 'info';
}
header('Location: ' . Site::url('account/integrations/teams'));
exit();
