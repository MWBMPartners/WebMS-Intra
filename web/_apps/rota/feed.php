<?php
// Path: public_html/rota/feed.php
/**
 * -----------------------------------------------------------------------------
 * Rota — a member's own duties as a calendar file 🗓️ (#1263 M19, D-272)
 * -----------------------------------------------------------------------------
 * `/rota.ics?token=SECRET` answers a calendar file listing the duties of ONE
 * person in ONE organisation. No sign-in: the secret is the key, like any
 * calendar subscription. Everything about the secret and who it may serve is
 * decided by `RotaFeed::resolve()`; this page only turns "no" into one plain
 * answer, the same for a made-up secret, an old one replaced by a new link, and
 * a person who has left, been erased or been merged away.
 *
 * `token` is dropped from the access log (Logger::TOKEN_PARAMETERS).
 *
 * @package   Portal\Rota
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1263
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Ical;
use Portal\Core\RotaFeed;
use Portal\Core\Site;

$token = $_GET['token'] ?? '';
$who   = is_string($token) === true ? RotaFeed::resolve(App::db(), $token) : null;
if ($who === null) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit('Invalid link.');
}

$siteId = $who['siteID'];
// The title is the LINK's organisation's name, never the one the address
// happened to resolve to (App::settings() holds the request's organisation).
$name   = trim((string) (App::settingForSite('site.name', $siteId) ?? ''));
if ($name === '') {
    $name = 'Portal';
}
// The file's own zone is the zone of the organisation the link is for (never
// the organisation the address was asked of): a duty is a reading on that clock.
$ics = Ical::emit($name . ' — My duties', RotaFeed::entries(App::db(), $siteId, $who['userID']), Site::timezone($siteId));

header('Content-Type: text/calendar; charset=utf-8');
header('Cache-Control: private, max-age=900');
header('Content-Disposition: inline; filename="my-duties.ics"');
echo $ics;
