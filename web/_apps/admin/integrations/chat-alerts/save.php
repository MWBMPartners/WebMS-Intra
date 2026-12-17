<?php
// Path: _apps/admin/integrations/chat-alerts/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Chat alerts: add, change, switch off, delete and test a channel 💬
 * -----------------------------------------------------------------------------
 * One POST handler for the page beside it. `action` is one of: add, update,
 * toggle, delete, test.
 *
 * THE ADDRESS IS A SECRET. It is judged by `ChatAlerts::checkAddress()` (the
 * chat service's own hosts only), sealed with `SecretSettings::seal()`, and
 * never printed, flashed, logged or recorded. A refusal says what is wrong in
 * plain words and never quotes what was typed. Leaving the address box empty
 * on an update keeps the saved address (the page cannot show it back).
 *
 * "Did the field ARRIVE" is asked, never what it holds (#677): a post without
 * `eventKeys_shown` changes no notice choices, so a toggle cannot wipe them.
 *
 * Activity lines hold fixed words and numbers only.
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
use Portal\Core\ChatAlerts;
use Portal\Core\Logger;
use Portal\Core\SecretSettings;
use Portal\Core\Site;

$back = Site::url('admin/integrations/chat-alerts');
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

$action    = (string) ($_POST['action'] ?? '');
$channelId = (int) ($_POST['channelID'] ?? 0);

/** The channel's row, for this organisation only. */
$load = static function (int $id) use ($mysqli, $siteId): ?array {
    $stmt = $mysqli->prepare(
        'SELECT `channelID`, `service`, `webhookSealed`, `isActive` FROM `tblChatAlertChannel` WHERE `channelID` = ? AND `siteID` = ? LIMIT 1'
    );
    $stmt->bind_param('ii', $id, $siteId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row === null ? null : $row;
};

/** Judge and seal a typed address: [sealed, error]. */
$prepareAddress = static function (string $service, string $typed): array {
    $checked = ChatAlerts::checkAddress($service, $typed);
    if ($checked['ok'] === false) {
        return ['', $checked['reason']];
    }
    $sealed = SecretSettings::seal($checked['url']);
    if ($sealed === null || $sealed === '') {
        return ['', 'The portal could not scramble the address to keep it safe, because this installation has no working key file. Ask whoever looks after the server to check it, then try again.'];
    }

    return [$sealed, ''];
};

if ($action === 'add') {
    $label   = trim((string) ($_POST['channelLabel'] ?? ''));
    $service = (string) ($_POST['service'] ?? '');
    if ($label === '' || mb_strlen($label) > 100) {
        $finish('Give the channel a name of up to 100 letters, so you can tell it apart here.', 'danger');
    }
    $count = 0;
    $stmt = $mysqli->prepare('SELECT COUNT(*) FROM `tblChatAlertChannel` WHERE `siteID` = ?');
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $stmt->bind_result($count);
    $stmt->fetch();
    $stmt->close();
    if ((int) $count >= ChatAlerts::MAX_CHANNELS) {
        $finish('This organisation already has ' . ChatAlerts::MAX_CHANNELS . ' channels, which is the most. Delete one first.', 'danger');
    }
    [$sealed, $error] = $prepareAddress($service, (string) ($_POST['address'] ?? ''));
    if ($error !== '') {
        $finish($error, 'danger');
    }
    // A new channel is told about NOTHING until somebody chooses.
    $keys = ChatAlerts::joinEvents($_POST['eventKeys'] ?? []);
    $stmt = $mysqli->prepare(
        'INSERT INTO `tblChatAlertChannel` (`siteID`, `channelLabel`, `service`, `webhookSealed`, `eventKeys`, `isActive`) VALUES (?, ?, ?, ?, ?, 1)'
    );
    $stmt->bind_param('issss', $siteId, $label, $service, $sealed, $keys);
    $stmt->execute();
    $newId = (int) $mysqli->insert_id;
    $stmt->close();
    Logger::activity('ChatAlertChannelAdded', 'Added chat alert channel #' . $newId . ' for organisation #' . $siteId, $userId);
    $finish('Channel added. Press "Send a test message" to check it works.', 'success');
}

$row = $load($channelId);
if ($row === null) {
    $finish('That channel could not be found, so nothing was changed.', 'danger');
}

if ($action === 'update') {
    $label = trim((string) ($_POST['channelLabel'] ?? ''));
    if ($label === '' || mb_strlen($label) > 100) {
        $finish('Give the channel a name of up to 100 letters.', 'danger');
    }
    $typed  = trim((string) ($_POST['address'] ?? ''));
    $sealed = (string) $row['webhookSealed'];
    if ($typed !== '') {
        [$sealed, $error] = $prepareAddress((string) $row['service'], $typed);
        if ($error !== '') {
            $finish($error, 'danger');
        }
    }
    // Ask whether the tick-boxes ARRIVED: a post that does not carry them
    // leaves the saved choices alone.
    if (array_key_exists('eventKeys_shown', $_POST) === true) {
        $keys = ChatAlerts::joinEvents($_POST['eventKeys'] ?? []);
        $stmt = $mysqli->prepare('UPDATE `tblChatAlertChannel` SET `channelLabel` = ?, `webhookSealed` = ?, `eventKeys` = ? WHERE `channelID` = ? AND `siteID` = ?');
        $stmt->bind_param('sssii', $label, $sealed, $keys, $channelId, $siteId);
    } else {
        $stmt = $mysqli->prepare('UPDATE `tblChatAlertChannel` SET `channelLabel` = ?, `webhookSealed` = ? WHERE `channelID` = ? AND `siteID` = ?');
        $stmt->bind_param('ssii', $label, $sealed, $channelId, $siteId);
    }
    $stmt->execute();
    $stmt->close();
    Logger::activity('ChatAlertChannelChanged', 'Changed chat alert channel #' . $channelId . ($typed !== '' ? ' (new address saved)' : ''), $userId);
    $finish('Saved.', 'success');
}

if ($action === 'toggle') {
    $now = (int) $row['isActive'] === 1 ? 0 : 1;
    $stmt = $mysqli->prepare('UPDATE `tblChatAlertChannel` SET `isActive` = ? WHERE `channelID` = ? AND `siteID` = ?');
    $stmt->bind_param('iii', $now, $channelId, $siteId);
    $stmt->execute();
    $stmt->close();
    Logger::activity('ChatAlertChannelSwitched', 'Switched chat alert channel #' . $channelId . ($now === 1 ? ' on' : ' off'), $userId);
    $finish($now === 1 ? 'Channel switched on.' : 'Channel switched off. Nothing will be sent to it until you switch it on.', 'success');
}

if ($action === 'delete') {
    $stmt = $mysqli->prepare('DELETE FROM `tblChatAlertChannel` WHERE `channelID` = ? AND `siteID` = ?');
    $stmt->bind_param('ii', $channelId, $siteId);
    $stmt->execute();
    $stmt->close();
    Logger::activity('ChatAlertChannelDeleted', 'Deleted chat alert channel #' . $channelId, $userId);
    $finish('Channel deleted. The address in the chat tool still works until you remove it there too.', 'success');
}

if ($action === 'test') {
    $address = SecretSettings::open((string) $row['webhookSealed']);
    $word    = $address === null
        ? 'not-set-up'
        : ChatAlerts::deliver(
            (string) $row['service'],
            $address,
            ChatAlerts::messageFor('test'),
            \Portal\Core\PortalAddress::absolute('admin/integrations/chat-alerts')
        );
    ChatAlerts::recordResult($mysqli, $channelId, $siteId, $word);
    Logger::activity('ChatAlertTestSent', 'Sent a test message to chat alert channel #' . $channelId . ': ' . $word, $userId);
    $words = ChatAlerts::RESULT_WORDS[$word] ?? ChatAlerts::RESULT_WORDS['failed'];
    $finish(
        $word === 'sent'
            ? $words . ' Look in the channel for the test message.'
            : 'The test message was not delivered. ' . $words,
        $word === 'sent' ? 'success' : 'danger'
    );
}

$finish('Nothing was done: that button was not recognised.', 'warning');
