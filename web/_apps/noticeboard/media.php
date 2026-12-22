<?php
// Path: _apps/noticeboard/media.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — Public Media Handler 🖼️ (#363)
 * -----------------------------------------------------------------------------
 * GET /noticeboard/media?f=<storedName>[&token=<48 hex>]
 *
 * Streams an uploaded notice picture or video back out by its server-generated
 * random name. NOT public (D-285): the route is unprotected only because a
 * signed-out foyer screen and a share link must be able to ask, and
 * `NoticeboardMedia::mayServe()` decides every fetch — the board's audience
 * for a signed-in person, or a notice's share link, or the foyer screen's link
 * (the `token` parameter, named so the logs blank it). A refusal is the same
 * 404 an unknown file gets, and nothing is cached: every answer is judged
 * again at each fetch, so a switched-off link or a person who has left stops
 * working at once. This handler serves BYTES ONLY; it never reveals anything
 * about the owning notice.
 *
 * 🛡️ Path-traversal / arbitrary-file-read hardening (defence in depth):
 *   1. `f` is validated against a strict `^[a-f0-9]{32}\.ext$` pattern BEFORE
 *      it touches anything — no dots, slashes, or any other character can
 *      ever reach the filesystem join below.
 *   2. Even a string that happens to match that pattern must ALSO exist as a
 *      row in tblNoticeboardUploads (the ledger upload.php writes) — a stray
 *      file that was never actually recorded is never served, so this isn't
 *      "trust the regex", it's "trust the regex AND the DB".
 *   3. The physical path is built by joining PORTAL_ROOT/_uploads/noticeboard/
 *      with ONLY the validated basename — client input never contributes a
 *      path segment, and basename() is applied again as a last-resort belt.
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/363
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ByteRange;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardMedia;
use Portal\Core\Site;
use Portal\Core\Router;

// 🛡️ Strict token format — 32 lowercase hex chars (bin2hex(random_bytes(16)))
//    + one of the allowlisted extensions. Anything else is rejected before
//    it ever reaches a filesystem call.
$requested = (string) ($_GET['f'] ?? '');
if (preg_match('/^[a-f0-9]{32}\.(png|jpg|jpeg|gif|webp|mp4|webm)$/', $requested) !== 1) {
    Router::renderError(404);
    return;
}

$db = App::db();

// 🔍 Resolve the name against the ledger. A filename that merely LOOKS right but was never recorded
//    (or was already cleaned up) 404s here.
$stmt = $db->prepare(
    'SELECT storedName, mimeType FROM tblNoticeboardUploads WHERE storedName = ? LIMIT 1'
);
if ($stmt === false) {
    Router::renderError(500);
    return;
}
$stmt->bind_param('s', $requested);
$stmt->execute();
$upload = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($upload === null) {
    Router::renderError(404);
    return;
}

// 🛡️ Re-derive the basename from the DB row (not the raw $_GET value) and
//    apply basename() again as a last-resort belt — the physical path never
//    incorporates anything the client supplied directly.
$storedName = basename((string) $upload['storedName']);

// 🔒 D-285: who may fetch it is decided in ONE place. It covers the organisation, a suggestion's private file
//    (#1257 B4: only the member who sent it and the board's managers), a share link, the foyer screen's link and
//    the board's audience. The same 404 for "unknown" and "not allowed".
Auth::ensureSession();
$tokenParam = $_GET['token'] ?? null;
$token      = is_string($tokenParam) === true ? $tokenParam : null;
if (NoticeboardMedia::mayServe($db, Site::id(), $storedName, NoticeboardBoards::sessionViewerId(), $token) === false) {
    Router::renderError(404);
    return;
}
$filePath   = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR
            . 'noticeboard' . DIRECTORY_SEPARATOR . $storedName;

if (is_readable($filePath) === false) {
    Router::renderError(404);
    return;
}

// 📤 Serve — never cached by anybody but the person's own browser, and not even there (D-285): the answer
//    depends on who asks and on whether a link is still switched on, so every fetch is judged again. A
//    referrer is withheld so a link's token is not passed on to another site.
//
//    🎞️ The bytes go out through `ByteRange::send()` (#880), the ONE place a
//    `Range:` request is answered. A poster can be a VIDEO, and Safari will
//    not play a video from a server that cannot send it in pieces (206 with
//    `Content-Range`, and `Accept-Ranges: bytes` on every answer). This
//    used to send `Content-Length` and the whole file with `readfile()`,
//    which every other browser accepted and Safari did not. `send()` sets
//    `Content-Length` itself, because for a piece it is the piece's length.
//    Every check above — the name's shape, the ledger row, the file being
//    there — still comes first: nothing is sent until they have all passed.
$mimeType = (string) ($upload['mimeType'] ?? 'application/octet-stream');
header('Content-Type: ' . $mimeType);
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
if (ByteRange::send($filePath) === false) {
    // The file could not be opened after all. `send()` sent nothing, so the
    // ordinary "not found" page can still be drawn — without the headers
    // set above for a file that is not coming.
    header_remove('Content-Type');
    header_remove('Cache-Control');
    header_remove('Referrer-Policy');
    Router::renderError(404);
    return;
}
exit();
