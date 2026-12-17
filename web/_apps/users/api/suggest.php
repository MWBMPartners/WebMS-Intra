<?php
// Path: _apps/users/api/suggest.php
/**
 * -----------------------------------------------------------------------------
 * Suggestions for a setting that points at a role, a person or a venue
 * -----------------------------------------------------------------------------
 * `GET /api/users/suggest?kind=role|person|venue&q=<what was typed>`
 *
 * Feeds the auto-suggest box on the Settings pages (assets/js/portal-suggest.js).
 * It answers with at most ten matches, each only a stored value and the words
 * to show: a role's short name and name, a venue's number and name, a person's
 * number and full name. Never an e-mail address, a telephone number or
 * anything else about a person.
 *
 * Who may ask: a signed-in ADMINISTRATOR of the organisation that is open,
 * through the sign-in session. An API key is refused (there is no person at a
 * key to be shown names), and so is everybody else. Everything is limited to
 * the open organisation. The lookups themselves are in SettingPickers.
 *
 * It lives in the `users` folder because accounts belong to the portal, not to
 * one app (see AppRegistry::API_FOLDER_APPS), and it is gated by its own
 * switch, `api.users.suggest.enabled`. Read-only: no form token is needed or
 * handed back.
 *
 * @package   Portal\API
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\ApiAuth;
use Portal\Core\ApiResponse;
use Portal\Core\App;
use Portal\Core\SettingPickers;
use Portal\Core\Site;

ApiAuth::requireMethod('GET');

// A key is not a person looking at a settings page.
if (ApiAuth::isBearer() === true) {
    ApiResponse::error('This lookup is for people signed in to the portal, not for API keys', 403);
}
ApiResponse::requireAdmin();

$kind = is_string($_GET['kind'] ?? null) === true ? $_GET['kind'] : '';
$typed = is_string($_GET['q'] ?? null) === true ? $_GET['q'] : '';
if (SettingPickers::isKind($kind) === false) {
    ApiResponse::error('kind must be role, person or venue', 400);
}

ApiResponse::success([
    'kind'    => $kind,
    'results' => SettingPickers::suggest(App::db(), $kind, Site::id(), $typed),
]);
