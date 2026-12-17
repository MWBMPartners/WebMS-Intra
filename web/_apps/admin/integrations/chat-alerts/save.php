<?php
// Path: _apps/admin/integrations/chat-alerts/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Chat alerts: save, send a test message, or remove the address 💬
 * -----------------------------------------------------------------------------
 * One POST handler with three actions, for THIS organisation only:
 *
 *   save    the channel's address (optional: a blank box keeps the address
 *           already stored, because the page never shows it) and which kinds
 *           of event post. `ChatAlerts::save()` checks the company and the
 *           address, encrypts the address through `SecretSettings::seal()`
 *           and refuses to store it if it cannot.
 *   test    sends one clearly labelled message to the saved address, now, and
 *           flashes what happened in plain words.
 *   remove  forgets the address and stops posting.
 *
 * THE ADDRESS IS A SECRET. It is never put in a flash message, the activity
 * log or the error log, and no refusal quotes any part of it (the same rule
 * as the webhooks page, #615). Ask whether a field ARRIVED, never what it
 * holds (#677): a post without the box keeps the stored address.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ChatAlerts;
use Portal\Core\Site;

$back = Site::url('admin/integrations/chat-alerts');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $back, true, 302);
    exit();
}

// 🛡️ Admin gate — the same as the webhooks page.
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
$action = is_string($_POST['action'] ?? null) === true ? $_POST['action'] : '';

/** Say how it went and go back to the page. */
$finish = static function (bool $ok, string $message) use ($back): void {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $ok === true ? 'success' : 'danger';
    header('Location: ' . $back, true, 302);
    exit();
};

if ($action === 'save') {
    // 🪤 A box that did not arrive means "keep"; a box that arrived empty means "keep" too.
    $typed = is_string($_POST['address'] ?? null) === true ? trim($_POST['address']) : '';
    // Only the NAMES the page offers are read; ChatAlerts::save() drops any other.
    $events = [];
    if (is_array($_POST['events'] ?? null) === true) {
        foreach ($_POST['events'] as $kind) {
            if (is_string($kind) === true) {
                $events[] = $kind;
            }
        }
    }
    $result = ChatAlerts::save($mysqli, $siteId, $typed === '' ? null : $typed, $events, $userId);
    $finish($result['saved'], $result['message']);
}

if ($action === 'test') {
    // ⏱️ One test every few seconds is plenty, and the button is not a way to flood a channel.
    $last = (int) ($_SESSION['chat_alerts_test_at'] ?? 0);
    if (time() - $last < 5) {
        $finish(false, 'Please wait a few seconds between test messages.');
    }
    $_SESSION['chat_alerts_test_at'] = time();
    $result = ChatAlerts::sendTest($mysqli, $siteId, $userId);
    $finish($result['ok'], $result['message']);
}

if ($action === 'remove') {
    $result = ChatAlerts::remove($mysqli, $siteId, $userId);
    $finish($result['saved'], $result['message']);
}

$finish(false, 'Nothing was chosen, so nothing was done.');
