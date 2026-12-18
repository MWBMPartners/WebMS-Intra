<?php
// Path: _apps/admin/integrations/mailercloud/save.php
/**
 * Admin — Mailercloud: save the settings, or check the key. One POST handler
 * for the page beside it (`action` is save or check). The key is sealed with
 * SecretSettings and never logged or printed; activity lines hold no key, no
 * list and no address.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Mailercloud;
use Portal\Core\SecretSettings;
use Portal\Core\Site;

$back = Site::url('admin/integrations/mailercloud');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ' . $back, true, 302);
    exit();
}
Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}
if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$finish = static function (string $words, string $type) use ($back): void {
    $_SESSION['flash_msg']  = $words;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $back, true, 302);
    exit();
};
$action = (string) ($_POST['action'] ?? '');

if ($action === 'check') {
    $current = Mailercloud::setupFor($mysqli, $siteId);
    if ($current === null || $current['key'] === '') {
        $finish('There is no saved key to check.', 'warning');
    }
    $word = Mailercloud::checkConnection($current['key']);
    Mailercloud::recordResult($mysqli, $siteId, $word);
    Logger::activity('MailercloudChecked', 'Checked the Mailercloud connection for organisation #' . $siteId . ': ' . $word, $userId);
    $finish(Mailercloud::RESULT_WORDS[$word] ?? Mailercloud::RESULT_WORDS['failed'], $word === 'ok' ? 'success' : 'danger');
}

if ($action !== 'save') {
    $finish('That was not something this page can do.', 'danger');
}

$typedKey = trim((string) ($_POST['apiKey'] ?? ''));
$listIn   = Mailercloud::checkListId((string) ($_POST['listId'] ?? ''));
$active   = (string) ($_POST['isActive'] ?? '') === '1' ? 1 : 0;

$sealed = null;
if ($typedKey !== '') {
    $k = Mailercloud::checkKey($typedKey);
    if ($k['ok'] === false) {
        $finish($k['reason'], 'danger');
    }
    $sealed = SecretSettings::seal($k['key']);
    if ($sealed === null) {
        $finish('The key could not be saved safely, because this installation has no working key file.', 'danger');
    }
}
$existing = Mailercloud::setupFor($mysqli, $siteId);
$haveKey  = $sealed !== null || ($existing !== null && $existing['key'] !== '');
$listId   = $listIn['ok'] === true ? $listIn['listId'] : '';
if ($active === 1 && ($haveKey === false || $listId === '')) {
    $finish($listIn['ok'] === false && trim((string) ($_POST['listId'] ?? '')) !== '' ? $listIn['reason'] : 'To switch this on, save a key and a list identifier first.', 'danger');
}
if ($listIn['ok'] === false && trim((string) ($_POST['listId'] ?? '')) !== '') {
    $finish($listIn['reason'], 'danger');
}

if ($sealed !== null) {
    $stmt = $mysqli->prepare(
        'INSERT INTO tblMailercloudSetup (siteID, isActive, apiKeySealed, listId) VALUES (?, ?, ?, ?) '
        . 'ON DUPLICATE KEY UPDATE isActive = VALUES(isActive), apiKeySealed = VALUES(apiKeySealed), listId = VALUES(listId)'
    );
    $stmt->bind_param('iiss', $siteId, $active, $sealed, $listId);
} else {
    $stmt = $mysqli->prepare(
        'INSERT INTO tblMailercloudSetup (siteID, isActive, listId) VALUES (?, ?, ?) '
        . 'ON DUPLICATE KEY UPDATE isActive = VALUES(isActive), listId = VALUES(listId)'
    );
    $stmt->bind_param('iis', $siteId, $active, $listId);
}
$stmt->execute();
$stmt->close();

Logger::activity('MailercloudSaved', 'Saved the Mailercloud settings for organisation #' . $siteId . ' (' . ($active === 1 ? 'on' : 'off') . ')', $userId);
$finish($active === 1
    ? 'Saved. Members who ticked the newsletter choice are added at the next run of the mail job.'
    : 'Saved. Syncing is off; anybody the portal added is taken off the list at the next run of the mail job.', 'success');
