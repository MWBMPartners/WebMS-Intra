<?php
// Path: _apps/noticeboard/api/save.php
/**
 * POST /api/noticeboard/save — ONE notice per request (#1162).
 *
 *   { "poster": { ... } }                  add (no `id`, or an id that is not "p<number>")
 *   { "poster": { "id": "p42", "revision": 3, ... } }   change notice 42
 *   { "remove": "p42", "revision": 3 }     take notice 42 off the board
 *
 * WHY ONE AT A TIME. This used to take the WHOLE board and soft-delete every
 * notice not in the list, so whatever a browser happened to hold — its demo
 * posters while the board loaded, an empty list after a failed load, a tab left
 * open over lunch — became the board and hid everybody else's notices. Now a
 * request can only touch the notice it names, and a change or a removal says
 * which version of it (`revision`) the person was looking at: if somebody else
 * has changed or removed it since, nothing is written and the answer says so.
 *
 * The old `{ "posters": [...] }` shape is refused on purpose. Keeping it for API
 * keys would keep the fault alive for them.
 *
 * Site admins only; CSRF-protected for a session. Field checks live in
 * Portal\Core\NoticeboardPosters::judge(). Ticking a notice onto the public
 * website (website.php) does not move `revision`: it writes columns this handler
 * never sends, and must not make an open board's next save look like a clash.
 *
 * @package   Portal\Apps\Noticeboard
 */

declare(strict_types=1);

use Portal\Core\ApiAuth;
use Portal\Core\App;
use Portal\Core\ApiResponse;
use Portal\Core\Logger;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardEvents;
use Portal\Core\NoticeboardManage;
use Portal\Core\NoticeboardMedia;
use Portal\Core\NoticeboardPosters;
use Portal\Core\NoticeboardSchedule;
use Portal\Core\NoticeboardSuggestions;
use Portal\Core\NoticeboardVideo;
use Portal\Core\Site;

ApiAuth::requireMethod('POST');
// api.noticeboard.save.enabled is already gated per-site by
// ApiRouter::resolveEnabledFlag before this handler runs (#323 Phase 2); a
// second handler-level check via App::settings() would read the frozen
// host-site snapshot and could wrongly 403 a valid bearer request.
$body = ApiAuth::requireWrite('noticeboard:write', sessionNeedsAdmin: false);

// 🛡️ Site-admin gate — kept verbatim. This is a distinct, finer-grained check
// than ApiAuth's sessionNeedsAdmin (isSiteAdmin(), not isAdmin()), so it stays
// here rather than folding into the ApiAuth call.
//
// WHAT THIS DOES NOT DO, because the comment here used to say the opposite
// (corrected 30 October 2026, #641): it does NOT apply to a bearer key. The
// `ApiAuth::source() === 'session'` term SKIPS the whole test for a key, so a
// key holding `noticeboard:write` passes with no organisation-administrator
// check at all. That is the house convention - a key's authority is its scope,
// and seven other files under _apps contain this same source() test - but the old wording
// claimed App::isSiteAdmin() being session-only meant it "fails closed for
// bearer keys too", which is the opposite of what the condition does: the
// test is not failed for a key, it is never reached.
//
// The #323 Phase 2 B3 report's follow-up still stands - deciding whether a
// site-pinned key should count as a site admin here - but it is a question
// about what the gate SHOULD do, not a description of what it does.
//
// 📌 #1257: with several boards the gate is "may manage THIS board" (an
//    administrator, a holder of `noticeboard.manage`, or a manager named for it),
//    decided by NoticeboardBoards::boardForWrite() once the storage is there. The
//    old test above stays as it was until then, and for a key it is still skipped.
$db     = App::db();
$siteId = Site::id();
$userId = ApiAuth::actorUserId();
$write  = NoticeboardBoards::boardForWrite($db, $siteId, $body['board'] ?? null, ApiAuth::source() === 'session', (int) $userId);
if ($write['error'] !== null) {
    ApiResponse::error($write['error'], $write['status']);
}
$board = $write['board'];
if ($board === null && ApiAuth::source() === 'session' && App::isSiteAdmin() === false) {
    ApiResponse::error('Admin access required', 403);
}

// ↩️ #1257 (B3, item 18): { "restore": "p42", "revision": 5 } puts a notice removed in the last 30 days back (the board's
//    "Removed. Undo" and the manage page's "Recently removed" list both end here). It is for a PERSON who manages the board
//    (a key does not undo a removal), and the rights are asked AGAIN under the board's lock by NoticeboardManage::restore()
//    (#647). The notice comes back OFF the public website, and as a draft only if it was one. `revision` is the version the
//    removal's own answer gave; a notice changed since is refused, never overwritten.
if (array_key_exists('restore', $body) === true) {
    if ($board === null || ApiAuth::source() !== 'session') {
        ApiResponse::error('Putting a notice back is done from the board, by a person who manages it.', 403);
    }
    $restoreId = is_string($body['restore'] ?? null) === true && preg_match('/^p(\d{1,9})$/', (string) $body['restore'], $rm) === 1 ? (int) $rm[1] : null;
    if ($restoreId === null || (is_int($body['revision'] ?? null) === false)) {
        ApiResponse::error('Send {"restore": "p<number>", "revision": <number>} to put a removed notice back.', 422);
    }
    $back = NoticeboardManage::restore($db, (int) $userId, $siteId, (int) $board['boardID'], $restoreId, (int) $body['revision']);
    if ($back['ok'] !== true) {
        ApiResponse::error($back['message'], in_array($back['status'], [403, 404, 409, 422], true) ? $back['status'] : 422);
    }
    $stmt = $db->prepare('SELECT ' . NoticeboardPosters::columnsFor($db) . ' FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ?');
    $stmt->bind_param('ii', $restoreId, $siteId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row === null) {
        ApiResponse::error('The notice was put back, but could not be read back. Reload the page.', 500);
    }
    ApiResponse::success(['poster' => NoticeboardPosters::shape($row, Site::timezone($siteId)), 'restored' => 'p' . $restoreId, 'message' => $back['message']]);
}

$shapeHelp = 'Send one notice: {"poster": {...}} to add or change it, or {"remove": "p<number>", "revision": <number>} to remove it. '
    . 'The whole-board shape {"posters": [...]} is no longer accepted.';
$hasPoster = array_key_exists('poster', $body);
$hasRemove = array_key_exists('remove', $body);
if (array_key_exists('posters', $body) === true || $hasPoster === $hasRemove) {
    ApiResponse::error($shapeHelp, 422);
}

$conflictChanged = 'Someone else changed this notice since you opened the board, so your change was not saved. Reload the page to see their version.';
$conflictRemoved = 'This notice was removed by someone else since you opened the board.';

/** "p42" → 42; anything else → null. Nine digits at most, so a browser's
 *  temporary id (letters, or "p" + a 13-digit clock reading) is never a row. */
$rowNumber = static function (mixed $id): ?int {
    if (is_string($id) === true && preg_match('/^p(\d{1,9})$/', $id, $m) === 1) {
        return (int) $m[1];
    }
    return null;
};


// ── Judge the whole request BEFORE anything is written ──────────────────────
$values   = null;
$clientId = null;
$posterId = null;
$revision = null;

if ($hasRemove === true) {
    $posterId = $rowNumber($body['remove']);
    if ($posterId === null) {
        ApiResponse::error($shapeHelp, 422);
    }
    $revision = $body['revision'] ?? null;
} else {
    $p = $body['poster'];
    if (is_array($p) === false) {
        ApiResponse::error($shapeHelp, 422);
    }
    // The board's own categories (D-268); a board with none uses the nine it has always offered.
    $boardCategories = $board === null ? [] : NoticeboardBoards::categoryNames($db, (int) $board['boardID'], $siteId);
    $judged = NoticeboardPosters::judge($p, $boardCategories === [] ? null : $boardCategories);
    if (isset($judged['error']) === true) {
        ApiResponse::error($judged['error'], 422);
    }
    $values   = $judged['values'];
    $rawId    = $p['id'] ?? null;
    $clientId = is_string($rawId) === true ? $rawId : null;
    $posterId = $rowNumber($rawId);
    $revision = $p['revision'] ?? null;

    // 🎬 A Vimeo link's picture needs Vimeo's own look-up, done HERE, once, before the transaction
    //    (never inside a lock, never when a page is drawn). If the notice already holds this very
    //    link and a picture of ours, that picture is reused and nobody is asked again. A failed
    //    look-up still saves the notice, with no picture, and says so (D-271).
    if ($judged['needsVimeoPicture'] === true) {
        $reuse = '';
        if ($posterId !== null) {
            $had = $db->prepare('SELECT `mediaUrl`, `thumbUrl` FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ?');
            $had->bind_param('ii', $posterId, $siteId);
            $had->execute();
            $old = $had->get_result()->fetch_assoc();
            $had->close();
            if ($old !== null && (string) $old['mediaUrl'] === $values['image']
                && NoticeboardVideo::isOwnThumbnail((string) $old['thumbUrl']) === true
            ) {
                $reuse = (string) $old['thumbUrl'];
            }
        }
        if ($reuse !== '') {
            $values['thumb'] = $reuse;
        } else {
            $video = NoticeboardVideo::parse($values['image']);
            $found = $video === null ? null : NoticeboardVideo::fetchVimeoThumbnail($video);
            if ($found !== null) {
                $values['thumb'] = $found;
            } else {
                $pictureNote = 'The notice was saved, but Vimeo did not give a picture for that video, so the card has no picture. '
                    . 'Check the video is public, or type a picture address of your own.';
            }
        }
    }
}

if ($values !== null && $values['keepSchedule'] === true && $posterId === null) {
    ApiResponse::error('Save the notice first, then set its repeat or run of days on its schedule page.', 422);
}
if ($posterId !== null && (is_int($revision) === false || $revision < 1)) {
    ApiResponse::error('Say which version of the notice you are changing: "revision" must be the number the list gave for it.', 422);
}

// 📌 The board part of every statement that names an existing notice: a number from another
//    board answers exactly like one that does not exist. Empty before migration 496.
$boardSql    = '';
$boardTypes  = '';
$boardParams = [];
if ($board !== null) {
    $bw          = NoticeboardBoards::boardWhere('', $board);
    $boardSql    = $bw['sql'];
    $boardTypes  = $bw['types'];
    $boardParams = $bw['params'];
}

// 📝 The picture description and details have columns only once migration 496 has run (the readers use the same test).
$hasExtra = $values !== null && NoticeboardBoards::ready($db) === true;

// 📝 #1257 (B2, item 26): "Save as draft". `draft` is read only when the post carries it, so a save from a client that does
//    not know it (an API key, an older page) leaves a notice exactly as published or as drafted as it was. A draft is left
//    out by the one live rule on every surface (NoticeboardSchedule::liveRows), so nothing here needs to hide it.
$draft = null;
if ($hasExtra === true && is_array($body['poster'] ?? null) === true && array_key_exists('draft', $body['poster']) === true) {
    if (is_bool($body['poster']['draft']) === false) {
        ApiResponse::error('The draft setting must be true or false.', 422);
    }
    $draft = $body['poster']['draft'] === true;
}
// The notice's title as it was when this request found it, for the activity line of a removal (see the log below).
$wasTitle = '';
$wasDraft = false;

App::beginTransaction();
$savedId = 0;
$refuse  = null;
try {
    if ($posterId !== null) {
        // 🔒 Read the row under a lock, inside the transaction, so nobody can
        //    change it between this look and the write below. The organisation
        //    is part of the look: another organisation's number is "not on this
        //    board", exactly like a number that does not exist.
        $lock = $db->prepare(
            'SELECT `isDeleted`, `revision`, `title`' . ($board !== null ? ', `scheduleType`, `eventID`, `isDraft`' : '') . ' FROM `tblNoticeboardPosters` '
            . 'WHERE `posterID` = ? AND `siteID` = ?' . $boardSql . ' FOR UPDATE'
        );
        $lock->bind_param('ii' . $boardTypes, $posterId, $siteId, ...$boardParams);
        $lock->execute();
        $current = $lock->get_result()->fetch_assoc();
        $lock->close();

        $wasTitle = (string) ($current['title'] ?? '');
        $wasDraft = (int) ($current['isDraft'] ?? 0) === 1;
        if ($current === null) {
            $refuse = ['That notice is not on this board.', 404];
        } elseif ((int) $current['isDeleted'] === 1) {
            $refuse = [$conflictRemoved, 409];
        } elseif ((int) $current['revision'] !== $revision) {
            $refuse = [$conflictChanged, 409];
        } elseif ($hasRemove === false && ($current['eventID'] ?? null) !== null) {
            // 📅 #1257 PE: a notice built from an event is the event's own; removing it from the board is allowed, editing it is not.
            $refuse = [NoticeboardEvents::ownedWords(), 422];
        } elseif ($hasRemove === false && $board !== null && NoticeboardSuggestions::isSuggestion($db, $siteId, $posterId) === true) {
            // 📝 #1257 B4: a member's unfinished suggestion goes live ONLY through its own approve step (the Suggestions page).
            //    Without this refusal a post of draft:false here (B2) would publish it unapproved, leaving its picture pending
            //    and its sender's name on a live notice.
            $refuse = [NoticeboardSuggestions::approveElsewhereWords(), 422];
        }
    }

    if ($refuse === null && $hasRemove === true) {
        // 🗑️ Off the board AND off the public website: a notice that came back
        //    later (a future "put back") must come back unticked.
        $del = $db->prepare(
            'UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1, `showOnWebsite` = 0, '
            . '`deletedAt` = UTC_TIMESTAMP(), `revision` = `revision` + 1, `updatedByID` = ? '
            . 'WHERE `posterID` = ? AND `siteID` = ?' . $boardSql . ' AND `isDeleted` = 0 AND `revision` = ?'
        );
        $del->bind_param('iii' . $boardTypes . 'i', $userId, $posterId, $siteId, ...[...$boardParams, $revision]);
        $del->execute();
        $done = $del->affected_rows;
        $del->close();
        if ($done !== 1) {
            $refuse = [$conflictChanged, 409];
        }
        $savedId = $posterId;
    } elseif ($refuse === null && $posterId !== null) {
        // ⏰ #1257: a notice with a repeat or a run of days arrives here with its word 'rule' or
        //    'range' when only its title or picture is edited on the board; the stored schedule is
        //    then left EXACTLY as it is (the full schedule page is the only place it changes).
        //    Choosing a one-off date or a weekly day on the board replaces a richer schedule with
        //    that simple one, and clears its end time and all-day mark with it.
        $v         = $values;
        $keepSched = $v['keepSchedule'] === true;
        // Asking to keep a repeat or a run of days on a notice that has none would silently change
        // nothing: say so instead (the schedule page is where a repeat is made).
        if ($keepSched === true && $board !== null && in_array((string) ($current['scheduleType'] ?? ''), ['rule', 'range'], true) === false) {
            $refuse = ['This notice has no repeat or run of days to keep. Choose its date or weekday, or set a repeat on its schedule page.', 422];
        }
        $sets  = ['`title` = ?', '`kicker` = ?', '`category` = ?'];
        $types = 'sss';
        $args  = [$v['title'], $v['kicker'], $v['category']];
        if ($keepSched === false) {
            array_push($sets, '`scheduleType` = ?', '`eventDate` = ?', '`weekday` = ?', '`eventTime` = ?');
            $types .= 'ssis';
            array_push($args, $v['schedule'], $v['date'], $v['weekday'], $v['time']);
            if ($board !== null) {
                $wasRich = in_array((string) ($current['scheduleType'] ?? ''), ['rule', 'range'], true);
                $sets[] = '`scheduleRule` = NULL';
                // An end time needs a start time; a start time typed on the board ends "all day".
                $sets[] = $wasRich === true ? '`endTime` = NULL' : '`endTime` = CASE WHEN ? IS NULL THEN NULL ELSE `endTime` END';
                $sets[] = $wasRich === true ? '`isAllDay` = 0' : '`isAllDay` = CASE WHEN ? IS NULL THEN `isAllDay` ELSE 0 END';
                if ($wasRich === false) {
                    $types .= 'ss';
                    array_push($args, $v['time'], $v['time']);
                }
            }
        }
        // 📝 #1257 (B1): the picture's description and the details, only when the post carried them (judge() leaves
        //    the key out otherwise, so a save from a form that does not know them keeps what is stored) and only
        //    once the storage has them (the same test the readers use).
        if ($hasExtra === true) {
            foreach (['altText', 'details'] as $col) {
                if (array_key_exists($col, $v) === true) {
                    $sets[]  = '`' . $col . '` = ?';
                    $types  .= 's';
                    $args[]  = $col === 'details' && $v[$col] === '' ? null : $v[$col];
                }
            }
        }
        // 📝 Draft or published, only when the post said which.
        if ($draft !== null) {
            $sets[]  = '`isDraft` = ?';
            $types  .= 'i';
            $args[]  = $draft === true ? 1 : 0;
        }
        array_push($sets, '`location` = ?', '`link` = ?', '`mediaType` = ?', '`mediaUrl` = ?', '`canvaUrl` = ?', '`thumbUrl` = ?',
            '`colorIndex` = ?', '`aspect` = ?', '`useSerif` = ?', '`showOverlay` = ?', '`updatedByID` = ?', '`revision` = `revision` + 1');
        $types .= 'ssssssisiii';
        array_push($args, $v['location'], $v['link'], $v['mediaType'], $v['image'], $v['canva'], $v['thumb'],
            $v['colorIndex'], $v['aspect'], $v['serif'], $v['overlay'], $userId);
        if ($refuse === null) {
            $up = $db->prepare(
                'UPDATE `tblNoticeboardPosters` SET ' . implode(', ', $sets)
                . ' WHERE `posterID` = ? AND `siteID` = ?' . $boardSql . ' AND `isDeleted` = 0 AND `revision` = ?'
            );
            $up->bind_param($types . 'ii' . $boardTypes . 'i', ...[...$args, $posterId, $siteId, ...$boardParams, $revision]);
            $up->execute();
            $done = $up->affected_rows;
            $up->close();
            if ($done !== 1) {
                $refuse = [$conflictChanged, 409];
            }
        }
        $savedId = $posterId;
    } elseif ($refuse === null) {
        // The next place in the line is counted per BOARD, so one board's notices never push another's.
        $next = $db->prepare(
            'SELECT COALESCE(MAX(`sortOrder`), 0) + 1 AS `n` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0' . $boardSql
        );
        $next->bind_param('i' . $boardTypes, $siteId, ...$boardParams);
        $next->execute();
        $order = (int) $next->get_result()->fetch_assoc()['n'];
        $next->close();

        // Every new notice names its board by number, never empty (D-268); before migration 496 there is no such column.
        $boardCol = $board === null ? '' : ', `boardID`';
        $boardVal = $board === null ? '' : ',?';
        // The picture's description and the details (#1257 B1), once the storage has them and the post carried them.
        $extraCols = [];
        if ($hasExtra === true) {
            foreach (['altText', 'details'] as $col) {
                if (array_key_exists($col, $values) === true) {
                    $extraCols[] = $col;
                }
            }
        }
        foreach ($extraCols as $col) {
            $boardCol .= ', `' . $col . '`';
            $boardVal .= ',?';
        }
        if ($draft !== null) {
            // A new notice saved as a draft is born hidden from readers (the column's own default is published).
            $boardCol .= ', `isDraft`';
            $boardVal .= ',?';
        }
        $ins = $db->prepare(
            'INSERT INTO `tblNoticeboardPosters` '
            . '(`siteID`, `title`, `kicker`, `category`, `scheduleType`, `eventDate`, `weekday`, `eventTime`, '
            . '`location`, `link`, `mediaType`, `mediaUrl`, `canvaUrl`, `thumbUrl`, `colorIndex`, `aspect`, `useSerif`, '
            . '`showOverlay`, `sortOrder`, `createdByID`, `updatedByID`' . $boardCol . ') '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?' . $boardVal . ')'
        );
        $v = $values;
        $insParams = [
            $siteId, $v['title'], $v['kicker'], $v['category'], $v['schedule'], $v['date'], $v['weekday'], $v['time'],
            $v['location'], $v['link'], $v['mediaType'], $v['image'], $v['canva'], $v['thumb'],
            $v['colorIndex'], $v['aspect'], $v['serif'], $v['overlay'], $order, $userId, $userId,
        ];
        $insTypes = 'isssssisssssssisiiiii';
        if ($board !== null) {
            $insParams[] = (int) $board['boardID'];
            $insTypes   .= 'i';
        }
        foreach ($extraCols as $col) {
            $insParams[] = $col === 'details' && $values[$col] === '' ? null : $values[$col];
            $insTypes   .= 's';
        }
        if ($draft !== null) {
            $insParams[] = $draft === true ? 1 : 0;
            $insTypes   .= 'i';
        }
        $ins->bind_param($insTypes, ...$insParams);
        $ins->execute();
        $savedId = (int) $db->insert_id;
        $ins->close();
    }

    if ($refuse !== null) {
        App::rollback();
    } else {
        App::commit();
    }
} catch (\Throwable $e) {
    App::rollback();
    ApiResponse::error('Could not save the notice', 500, $e->getMessage());
}

if ($refuse !== null) {
    ApiResponse::error($refuse[0], $refuse[1]);
}

if ($values !== null) {
    // 🔗 #363 — if the notice's picture is one of OUR uploads, stamp the upload
    //    row with the notice's number so the clean-up can tell "attached" from
    //    "abandoned". No-op for outside addresses, Canva and text notices.
    NoticeboardMedia::linkToPoster($siteId, $savedId, (string) $values['image']);
}

// 🧾 #1257 (B2, item 2): who added, changed, removed or drafted a notice. Fixed words, the notice's number, its board's
//    number only. NO title: a notice's title is often about a person ("Funeral: …") or is a member's own wording, and an
//    erasure cannot reach text inside a log description; the five manage-page log lines are numbers only too. After the commit, so a refused
//    request is never logged as done; Logger::activity() never throws.
$logBoard = $board !== null ? ' on board #' . (int) $board['boardID'] : '';
if ($values === null) {
    Logger::activity('NoticeboardNoticeRemoved', 'Notice #' . $savedId . $logBoard . ' removed.', $userId);
} else {
    if ($draft === true) {
        $logType = 'NoticeboardNoticeDrafted';
        $logVerb = $posterId === null ? 'added as a draft' : 'saved as a draft';
    } elseif ($posterId === null) {
        $logType = 'NoticeboardNoticeAdded';
        $logVerb = 'added';
    } else {
        $logType = 'NoticeboardNoticeChanged';
        $logVerb = ($draft === false && $wasDraft === true) ? 'published' : 'changed';
    }
    Logger::activity($logType, 'Notice #' . $savedId . $logBoard . ' ' . $logVerb . '.', $userId);
}

// 🗑️ #363 — clear out uploads nobody needs any more. AFTER the commit, and
//    best-effort (its own try/catch).
NoticeboardMedia::cleanupOrphans($siteId);

if ($values === null) {
    ApiResponse::success(['removed' => 'p' . $savedId, 'revision' => (int) $revision + 1]);
}

// 📤 Hand back the notice as it is now stored (the real "p<number>", its
//    revision, the link as stored), so the board can swap its temporary id
//    for the real one and the next change carries the right revision.
$stmt = $db->prepare(
    'SELECT ' . NoticeboardPosters::columnsFor($db) . ' FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ?'
);
$stmt->bind_param('ii', $savedId, $siteId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();
if ($row === null) {
    ApiResponse::error('The notice was saved, but could not be read back. Reload the page.', 500);
}

$answer = [
    'poster'   => NoticeboardPosters::shape($row, NoticeboardBoards::ready($db) === true ? Site::timezone($siteId) : null),
    'clientId' => $clientId,
];
if (isset($pictureNote) === true) {
    $answer['notice'] = $pictureNote;
}
// 📝 What the save changed or tidied for the manager, in plain words (for example an http:// link made https://).
//    Always a list, empty when nothing was changed, so the board can show each one next to the notice it saved.
$answer['notes'] = array_values(array_map('strval', $judged['notes'] ?? []));
ApiResponse::success($answer);
