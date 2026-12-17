<?php
// Path: _apps/geo/suggest.php
/**
 * -----------------------------------------------------------------------------
 * Geo — "suggest addresses as you type" AJAX proxy 💡
 * -----------------------------------------------------------------------------
 * Session-authed UI helper outside `api/*`, the same shape as `w3w-suggest.php`.
 * Answers only while a global administrator has switched
 * `geo.addressSuggest` on (Admin, Integrations, Geocoding); otherwise
 * `{ok:false, reason:'disabled'}` and nothing leaves the portal. The text typed
 * is passed to `Geocoder::suggest()` and is NEVER stored or logged.
 *
 * @package   Portal\Geo
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\Geocoder;

Auth::ensureSession();
Auth::requireLogin();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'reason' => 'method_not_allowed']);
    exit;
}
if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    echo json_encode(['ok' => false, 'reason' => 'csrf']);
    exit;
}

// 🔑 The form token was just spent (#1134, #768): every answer carries the
//    replacement as a top-level `csrfToken`. ONE closure makes every answer.
$answer = static function (array $body): never {
    $body['csrfToken'] = Auth::csrfToken();
    echo json_encode($body);
    exit;
};

if (Geocoder::suggestEnabled() === false) {
    $answer(['ok' => false, 'reason' => 'disabled']);
}

// 🚦 Soft per-session rate limit: at least 400 ms between calls.
$now  = microtime(true);
$last = (float) ($_SESSION['geo_suggest_last'] ?? 0);
if (($now - $last) < 0.4) {
    $answer(['ok' => false, 'reason' => 'throttled']);
}
$_SESSION['geo_suggest_last'] = $now;

// A non-string (`q[]=x`) is treated as nothing typed.
$q       = is_string($_POST['q'] ?? null) ? trim($_POST['q']) : '';
$country = is_string($_POST['countryCode'] ?? null) ? trim($_POST['countryCode']) : null;

$answer(['ok' => true, 'suggestions' => Geocoder::suggest($q, $country !== '' ? $country : null)]);
