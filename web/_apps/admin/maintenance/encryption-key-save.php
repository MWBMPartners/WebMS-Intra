<?php
// Path: web/_apps/admin/maintenance/encryption-key-save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Encryption key: the actions 🔑 (#582 item 3)
 * -----------------------------------------------------------------------------
 * Answers the three forms on `admin/maintenance/encryption-key` (POST only):
 *   action=start    change the key
 *   action=finish   re-seal anything still on a retired key
 *   action=delete   delete one retired key (fingerprint in `fp`)
 *
 * Every rule is `Portal\Core\KeyRotation`'s; this file only collects FACTS (who
 * is asking, what was typed, whether they signed in just now) and passes them
 * on, so the page and the class cannot disagree. Order of the gates here: a
 * global administrator, a POST, a good form token, then KeyRotation's own
 * (no emergency shutdown, the typed words, the fresh sign-in).
 *
 * THE FRESH SIGN-IN is spent (`SelfServicePassword::spendProof()`) only once
 * the key file has really been swapped (or the retired key really deleted):
 * a refusal costs the person nothing but the typing.
 *
 * Nothing here ever echoes a key or what was typed into the phrase box.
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
use Portal\Core\KeyRotation;
use Portal\Core\Logger;
use Portal\Core\Maintenance;
use Portal\Core\SelfServicePassword;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false || App::isRootAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed');
}

$back = Site::url('admin/maintenance/encryption-key');
$flash = static function (string $text, string $type) use ($back): never {
    $_SESSION['flash_msg']  = $text;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $back);
    exit();
};

// The form token is asked ONCE: a good answer replaces it (Auth::verifyCsrf()).
if (Auth::verifyCsrf((string) ($_POST['csrf_token'] ?? '')) === false) {
    $flash('This form had expired or was not sent from this page, so nothing has been changed. Please try again.', 'danger');
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$action = (string) ($_POST['action'] ?? '');
$facts  = [
    'isGlobalAdmin'  => App::isRootAdmin() === true,
    'emergency'      => Maintenance::emergencySource() !== Maintenance::EMERGENCY_NONE,
    'typed'          => is_string($_POST['confirm'] ?? null) ? (string) $_POST['confirm'] : '',
    'provedRecently' => SelfServicePassword::recentlyProvedThemselves($userId),
    'userId'         => $userId,
];
$db = App::db();

if ($action === 'start') {
    $result = KeyRotation::begin($db, $facts);
    if ($result['outcome'] === 'refused') {
        $flash(KeyRotation::refusalWords($result['reason']), 'danger');
    }
    // The key file really has been swapped: now the sign-in proof is used up.
    SelfServicePassword::spendProof();
    $text = 'The encryption key was changed. The new key\'s fingerprint is ' . $result['newFp'] . ' (the old one, ' . $result['oldFp']
        . ', is now kept in the retired keys file). ' . $result['resealed'] . ' stored values were re-sealed with the new key';
    $text .= $result['left'] > 0 ? ' and ' . $result['left'] . ' still use an old key: press Finish below.' : '.';
    $text .= ' ' . $result['homeEmptied'] . ' remembered home map positions were emptied.';
    $text .= ' DO THIS NOW: take a fresh copy of BOTH enc.key and retired-keys.json from the _auth_keys folder and keep them somewhere safe, away from the server.';
    foreach ($result['warnings'] as $warning) {
        $text .= ' ' . $warning;
    }
    $flash($text, $result['left'] > 0 || $result['warnings'] !== [] ? 'warning' : 'success');
}

if ($action === 'finish') {
    $result = KeyRotation::finish($db, $facts);
    if ($result['outcome'] === 'refused') {
        $flash(KeyRotation::refusalWords($result['reason']), 'danger');
    }
    $text = $result['resealed'] . ' stored values were re-sealed with the current key; ' . $result['left'] . ' still need an old key.';
    foreach ($result['warnings'] as $warning) {
        $text .= ' ' . $warning;
    }
    $flash($text, $result['left'] > 0 || $result['warnings'] !== [] ? 'warning' : 'success');
}

if ($action === 'delete') {
    $fingerprint = is_string($_POST['fp'] ?? null) ? strtolower(trim((string) $_POST['fp'])) : '';
    if (preg_match('/^[0-9a-f]{16}$/', $fingerprint) !== 1) {
        Logger::activity('EncryptionKeyChangeRefused', 'Deleting a retired encryption key was refused: bad_request.', $userId);
        $flash('That request was not understood. Nothing was changed.', 'danger');
    }
    $facts['acceptedCount'] = (($_POST['acceptLoss'] ?? '') === '1' && ctype_digit((string) ($_POST['acceptCount'] ?? '')))
        ? (int) $_POST['acceptCount'] : null;
    $result = KeyRotation::deleteRetired($db, $fingerprint, $facts);
    if ($result['outcome'] !== 'deleted') {
        $flash(KeyRotation::refusalWords($result['reason']), 'danger');
    }
    SelfServicePassword::spendProof();
    $flash('The retired key ' . substr($fingerprint, 0, 8) . ' was deleted. Backups made before the change that need it can no longer be opened with it.', 'success');
}

Logger::activity('EncryptionKeyChangeRefused', 'A request to the encryption key page was refused: bad_request.', $userId);
$flash('That request was not understood. Nothing was changed.', 'danger');
