<?php
// Path: _apps/account/integrations/teams/callback.php
/**
 * Microsoft sends the browser back here after the person agrees. Checks the
 * state, swaps the code for keys, asks who the account is, and stores the
 * connection (keys sealed) for the signed-in person in this organisation.
 *
 * THE STATE CHECK (the 27 October 2026 rule): the stored value must be a
 * NON-EMPTY string, and the returned one a string, before they are compared,
 * so `state=` with nothing stored can never match `''`. The stored value is
 * removed first, whatever happens, so it cannot be replayed. The account the
 * attempt was started by must also be the account signed in now.
 *
 * @package   Portal\Account
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\PortalAddress;
use Portal\Core\SecretSettings;
use Portal\Core\Site;
use Portal\Core\Teams;

Auth::ensureSession();
Auth::requireLogin();

$stored      = $_SESSION['teams_oauth_state'] ?? '';
$startedBy   = (int) ($_SESSION['teams_oauth_user'] ?? 0);
unset($_SESSION['teams_oauth_state'], $_SESSION['teams_oauth_user']);

$userId   = (int) ($_SESSION['user_id'] ?? 0);
$siteId   = Site::id();
$returnTo = Site::url('account/integrations/teams');

$fail = static function (string $words) use ($returnTo): void {
    $_SESSION['flash_msg']  = $words;
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . $returnTo);
    exit();
};

$state = $_GET['state'] ?? null;
$code  = $_GET['code'] ?? null;
if (is_string($stored) === false || $stored === '' || is_string($state) === false || $state === ''
    || hash_equals($stored, $state) === false || $startedBy !== $userId || $userId <= 0) {
    $fail('That Microsoft answer could not be matched to a connection you started here. Please press Connect again.');
}
if (is_string($_GET['error'] ?? null) === true) {
    // The person pressed Cancel, or their organisation needs an administrator
    // to approve the app first. Microsoft's own words are not shown: they can
    // be long and technical, and they are not ours to vouch for.
    $fail('Microsoft did not connect your account. If you pressed Cancel, try again when you are ready. If Microsoft said an administrator must approve the app, ask whoever looks after your organisation\'s Microsoft 365.');
}
if (is_string($code) === false || $code === '') {
    $fail('Microsoft sent no answer to connect with. Please press Connect again.');
}

$redirect = PortalAddress::absolute(Teams::CALLBACK_ROUTE);
$app      = Teams::appCredentials(App::settings());
if ($app === null || $redirect === '') {
    $fail('Microsoft Teams cannot be connected yet: the Microsoft app is not fully set up. Please tell an administrator.');
}

$tokens = Teams::exchangeCode($app, $code, $redirect);
$access = is_array($tokens) === true && is_string($tokens['access_token'] ?? null) === true ? (string) $tokens['access_token'] : '';
$refresh = is_array($tokens) === true && is_string($tokens['refresh_token'] ?? null) === true ? (string) $tokens['refresh_token'] : '';
if ($access === '' || $refresh === '') {
    $fail('Microsoft did not hand over the keys the portal needs. Please try again; if it keeps happening, tell an administrator.');
}

$me = Teams::fetchMe($access);
$msId = is_array($me) === true ? trim((string) ($me['id'] ?? '')) : '';
if ($msId === '') {
    $fail('The portal could not ask Microsoft which account you connected. Please try again.');
}
$msEmail = trim((string) ($me['mail'] ?? ($me['userPrincipalName'] ?? '')));
$msEmail = mb_substr($msEmail, 0, 255);
$msId    = mb_substr($msId, 0, 100);

$accessSealed  = SecretSettings::seal($access);
$refreshSealed = SecretSettings::seal($refresh);
if ($accessSealed === null || $refreshSealed === null || $refreshSealed === '') {
    // Never store a Microsoft key readable: refuse instead.
    $fail('Your account could not be connected because this portal cannot store keys safely right now (its encryption key is missing). Please tell an administrator.');
}

$expiresUtc = gmdate('Y-m-d H:i:s', Teams::expiresAtFrom($tokens, time()));
$scopes     = mb_substr(is_string($tokens['scope'] ?? null) === true ? (string) $tokens['scope'] : '', 0, 500);

// One connection per person per organisation: the unique key on
// (siteID, userID) has no empty part, so it really binds and this upsert
// replaces an older connection rather than adding a second one.
$stmt = $mysqli->prepare(
    'INSERT INTO `tblTeamsAccount` (`siteID`, `userID`, `teamsUserId`, `teamsAccountEmail`, `refreshTokenEnc`, `accessTokenEnc`, `accessTokenExpiresAt`, `scopes`) '
    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?) '
    . 'ON DUPLICATE KEY UPDATE `teamsUserId` = VALUES(`teamsUserId`), `teamsAccountEmail` = VALUES(`teamsAccountEmail`), '
    . '`refreshTokenEnc` = VALUES(`refreshTokenEnc`), `accessTokenEnc` = VALUES(`accessTokenEnc`), '
    . '`accessTokenExpiresAt` = VALUES(`accessTokenExpiresAt`), `scopes` = VALUES(`scopes`)'
);
$saved = false;
if ($stmt !== false) {
    $stmt->bind_param('iissssss', $siteId, $userId, $msId, $msEmail, $refreshSealed, $accessSealed, $expiresUtc, $scopes);
    $saved = $stmt->execute();
    $stmt->close();
}
if ($saved === false) {
    $fail('Your account could not be saved. Please try again.');
}

Logger::activity('TeamsAccountConnected', 'Connected a Microsoft account for Teams meetings', $userId);
$_SESSION['flash_msg']  = 'Your Microsoft account is connected. You can now add a Teams meeting to an event you look after.';
$_SESSION['flash_type'] = 'success';
header('Location: ' . $returnTo);
exit();
