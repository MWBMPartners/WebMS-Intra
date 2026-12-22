<?php
// Path: _apps/noticeboard/api/count.php
/**
 * POST /api/noticeboard/count — count one look at a notice on the members' board (#1257, B3; D-279).
 *
 *   { "board": "3", "poster": "p42", "kind": "open" }     kind: open | link | ics
 *
 * WHAT THIS RECORDS: one more on the day's total for that notice and kind, on the ORGANISATION'S own
 * calendar day. That is all. It does not read, and nothing it calls reads, who is asking: no account
 * number goes into the count, and the internet address, browser description, referrer, cookies and
 * session value are never touched here. `tools/audit-checks/check_noticeboard_counts_anonymous.py`
 * fails if any of them is read in this file or in `NoticeboardCounts`.
 *
 * WHO MAY COUNT: a signed-in person, for a notice they can see on that board as an ordinary reader right
 * now (`NoticeboardCounts::readerSees()`: the same rule the board's list applies). A notice that is
 * removed, a draft, a waiting suggestion, outside its days, on another organisation or on a board the
 * person may not open is the ONE answer "That notice is not here." (404). An API key counts nothing:
 * a key is not a person looking at a board. The public page, the QR scan and the file downloads are
 * counted by the server itself where they are served, never by this address.
 *
 * The same session counts the same notice and kind once a minute (`NoticeboardCountThrottle`); a repeat answers `counted: false`.
 *
 * Answers `{ "counted": true }` (or false when the look could not be written, which is silent for the
 * reader: a missed count must never trouble anybody). The form token is handed back in `meta.csrfToken`
 * as for every other board write.
 *
 * @package   Portal\Apps\Noticeboard
 */

declare(strict_types=1);

use Portal\Core\ApiAuth;
use Portal\Core\ApiResponse;
use Portal\Core\App;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardCounts;
use Portal\Core\NoticeboardCountThrottle;
use Portal\Core\Site;

ApiAuth::requireMethod('POST');
// api.noticeboard.count.enabled is gated per organisation by ApiRouter before this handler runs.
$body = ApiAuth::requireWrite('noticeboard:read', sessionNeedsAdmin: false);

$notHere = 'That notice is not here.';
if (ApiAuth::source() !== 'session') {
    ApiResponse::error($notHere, 404);
}

$kind = $body['kind'] ?? null;
if (is_string($kind) === false || in_array($kind, ['open', 'link', 'ics'], true) === false) {
    ApiResponse::error('Say what was looked at: "kind" must be open, link or ics.', 422);
}
$rawId = $body['poster'] ?? null;
if (is_string($rawId) === false || preg_match('/^p(\d{1,9})$/', $rawId, $m) !== 1) {
    ApiResponse::error($notHere, 404);
}
$posterId = (int) $m[1];

$db     = App::db();
$siteId = Site::id();
$userId = (int) ApiAuth::actorUserId();
$board  = NoticeboardBoards::boardFor($db, $siteId, $body['board'] ?? null);
if (NoticeboardCounts::readerSees($db, $userId, $siteId, $board, $posterId) === false) {
    ApiResponse::error($notHere, 404);
}

// 🚦 The same session counts the same notice and kind once a minute, so repeating this request cannot push a figure up.
//    The answer is the same quiet "not counted" as a failed write: a missed count must never trouble a reader.
if (NoticeboardCountThrottle::allow($posterId, $kind, time()) === false) {
    ApiResponse::success(['counted' => false]);
}

// The count: a number added to the day's total. Nothing about the reader is passed in.
ApiResponse::success(['counted' => NoticeboardCounts::bump($db, $siteId, $posterId, $kind)]);
