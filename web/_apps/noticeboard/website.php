<?php
// Path: _apps/noticeboard/website.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — which posters are on the public website 🌐 (#493, package P2a)
 * -----------------------------------------------------------------------------
 * Lists the organisation's posters, each with "Show on the public website" and
 * the optional first and last day (D-057, D-078). Address: /noticeboard/website.
 *
 * WHY A PAGE OF ITS OWN
 * ---------------------
 * The board's own editor is a generated bundle built from `dc-runtime`, which
 * is not in this repository (#623), so it cannot gain a control. Its save
 * (`api/noticeboard/save`) rewrites the whole board but names only the columns
 * it is given, so the three website columns survive every editor save and a
 * poster it creates starts OFF the website (migration 260). Deleting a poster
 * there takes it off the website too, so one brought back (an old editor tab
 * saving its id) is off until somebody ticks it again.
 *
 * WHO MAY CHANGE IT
 * -----------------
 * Whoever holds "Choose what appears on the public website" (`website.publish`,
 * D-077) — out of the box the organisation's administrators, and anybody given
 * the permission (the Website Editor role exists for it); this is the first
 * page a non-administrator can open that asks it. Anybody else
 * signed in sees each poster's state in words and no controls; a change they
 * post anyway is REFUSED with the reason and recorded, by the same judgement
 * events use (`PublicWebsite::judgePosterFields()`), never silently dropped.
 * The judgement is asked on the values read under a row lock inside the
 * transaction that writes (#647), so two people saving one poster cannot both
 * be judged against the value from before the other's save.
 *
 * WHAT IT DOES NOT DO
 * -------------------
 * It does not show anything to the public: the public door is #493 P4, and the
 * foyer slideshow is P2b. What reaches them is decided ONLY by
 * `PublicWebsite::posterWhere()`.
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\I18n;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardEvents;
use Portal\Core\NoticeboardPosters;
use Portal\Core\NoticeboardSchedule;
use Portal\Core\PublicWebsite;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$siteId  = Site::id();
$userId  = (int) ($_SESSION['user_id'] ?? 0);
$self    = Site::url('noticeboard/website');
$mayEdit = PublicWebsite::mayPublish($mysqli, $userId, $siteId);
$esc     = static fn (?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$today   = date('Y-m-d'); // the organisation's calendar: start-up sets PHP's zone to it

// 🔒 #1257 B4 fix 1: WHICH notices this person may see on this page, and so change. The route needs only a sign-in, so the page itself decides:
//    - a member's unfinished SUGGESTION is never listed or changeable here (it is not a notice yet, and it is private to its sender and the
//      board's managers) — even for somebody who may choose what is on the website;
//    - a notice of a board the person MANAGES is listed (drafts included);
//    - anything else only while it is live-able to every member: not a draft, on a board open to every member and not archived.
//    A board's own restricted audience, drafts and other boards' suggestions therefore never reach somebody who could not open them.
$boardsById = [];
$manageIds  = [];
$ready      = NoticeboardBoards::ready($mysqli) === true;
$withSuggest = $ready === true && \Portal\Core\NoticeboardSuggestions::ready($mysqli) === true;   // suggestState exists after migration 501
if ($ready === true) {
    foreach (\Portal\Core\NoticeboardManage::allBoardsWithArchived($mysqli, $siteId) as $b) {
        $boardsById[(int) $b['boardID']] = $b;
    }
    foreach (NoticeboardBoards::manageableBy($mysqli, $userId, $siteId) as $b) {
        $manageIds[(int) $b['boardID']] = true;
    }
}
$defaultBoardForPage = $ready === true ? (int) NoticeboardBoards::defaultBoardId($mysqli, $siteId) : 0;
/** May this person see (and so change the website ticks of) this notice row? Needs boardID, isDraft and suggestState. */
$maySeeNotice = static function (array $r) use ($boardsById, $manageIds, $defaultBoardForPage, $ready): bool {
    if ($ready === false) {
        return true;   // before migration 496 there are no boards, drafts or suggestions to hide
    }
    if (($r['suggestState'] ?? null) !== null && $r['suggestState'] !== '') {
        return false;
    }
    $bid = ($r['boardID'] ?? null) === null ? $defaultBoardForPage : (int) $r['boardID'];
    if (isset($manageIds[$bid]) === true) {
        return true;
    }
    $b = $boardsById[$bid] ?? null;

    return $b !== null && (int) $r['isDraft'] === 0 && (int) $b['isArchived'] === 0 && (string) $b['audience'] === 'members';
};

// =============================================================================
// 💾 Saving one poster's website fields
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $finish = static function (string $message, string $type) use ($self): never {
        $_SESSION['flash_msg']  = $message;
        $_SESSION['flash_type'] = $type;
        header('Location: ' . $self);
        exit();
    };
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $finish('Invalid or expired form token. Nothing was changed. Please try again.', 'danger');
    }
    $posterId = (is_string($_POST['posterID'] ?? null) === true && ctype_digit($_POST['posterID']) === true) ? (int) $_POST['posterID'] : 0;

    // ONLY what arrived is judged (#677): the marker says the form drew the
    // controls, so an unticked box (sent as nothing) means OFF; with no marker
    // the switch is left alone. The dates arrive as text fields when drawn.
    $arrived = [];
    if (($_POST['websiteFields'] ?? null) === '1') {
        $arrived['showOnWebsite'] = array_key_exists('showOnWebsite', $_POST) === true ? $_POST['showOnWebsite'] : '0';
    }
    foreach (['websiteFrom', 'websiteUntil'] as $field) {
        if (array_key_exists($field, $_POST) === true) {
            $arrived[$field] = $_POST[$field];
        }
    }

    $mysqli->begin_transaction();
    try {
        $stmt = $mysqli->prepare(
            'SELECT `posterID`, `title`, `showOnWebsite`, `websiteFrom`, `websiteUntil`' . ($ready === true ? ', `boardID`, `isDraft`' . ($withSuggest === true ? ', `suggestState`' : '') : '') . ' FROM `tblNoticeboardPosters` '
            . 'WHERE `posterID` = ? AND `siteID` = ? AND `isDeleted` = 0 FOR UPDATE'
        );
        $stmt->bind_param('ii', $posterId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        // Somebody who could not see this notice here gets the same answer as for one that does not exist.
        if ($row === null || $maySeeNotice($row) === false) {
            $mysqli->rollback();
            $finish('That poster could not be found on this noticeboard. Nothing was changed.', 'danger');
        }
        // 📅 #1257 PE: a notice built from an event goes on the public website only while the event itself is on it.
        if (($arrived['showOnWebsite'] ?? '0') === '1' || ($arrived['showOnWebsite'] ?? 0) === 1) {
            $whyNot = NoticeboardEvents::whyNotOnWebsite($mysqli, $siteId, $posterId);
            if ($whyNot !== '') {
                $mysqli->rollback();
                $finish($whyNot, 'danger');
            }
        }
        $judged = PublicWebsite::judgePosterFields($arrived, $row, PublicWebsite::mayPublish($mysqli, $userId, $siteId));
        if ($judged['ok'] !== true) {
            $mysqli->rollback();
            if ($judged['kind'] === 'forbidden') {
                PublicWebsite::recordPosterRefusal($posterId, (string) $row['title'], $judged, $userId > 0 ? $userId : null, 'Noticeboard, Public website');
            }
            $finish((string) $judged['reason'], 'danger');
        }
        if ($judged['changed'] === true) {
            $v   = $judged['values'];
            $upd = $mysqli->prepare(
                'UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = ?, `websiteFrom` = ?, `websiteUntil` = ?, `updatedByID` = ? '
                . 'WHERE `posterID` = ? AND `siteID` = ?'
            );
            $upd->bind_param('issiii', $v['showOnWebsite'], $v['websiteFrom'], $v['websiteUntil'], $userId, $posterId, $siteId);
            $upd->execute();
            $upd->close();
        }
        $mysqli->commit();
    } catch (\Throwable $e) {
        try {
            $mysqli->rollback();
        } catch (\Throwable $ignored) {
        }
        throw $e;
    }
    if ($judged['changed'] === true) {
        PublicWebsite::recordPosterChange($posterId, (string) $row['title'], $judged['changes'], $userId > 0 ? $userId : null, 'Noticeboard, Public website');
        $finish('Saved "' . (string) $row['title'] . '": ' . implode('; ', $judged['changes']) . '.', 'success');
    }
    $finish('Nothing was different for "' . (string) $row['title'] . '", so nothing changed.', 'info');
}

// =============================================================================
// 📖 What to draw
// =============================================================================
$posters = [];
$richColumns = NoticeboardBoards::ready($mysqli) === true;   // #1257: the schedule's columns exist after migration 496
$orgZone     = Site::timezone($siteId);
$stmt = $mysqli->prepare(
    'SELECT `posterID`, `title`, `scheduleType`, `eventDate`, `weekday`, `eventTime`, `showOnWebsite`, `websiteFrom`, `websiteUntil`'
    . ($richColumns === true ? ', `boardID`, `endTime`, `isAllDay`, `scheduleRule`, `isDraft`, `isFallback`, `eventID`' . ($withSuggest === true ? ', `suggestState`' : '') : '') . ' '
    . 'FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 ORDER BY `sortOrder` ASC, `eventDate` ASC, `posterID` ASC'
);
$stmt->bind_param('i', $siteId);
$stmt->execute();
$res = $stmt->get_result();
while ($r = $res->fetch_assoc()) {
    $posters[] = $r;
}
$stmt->close();
$posters = $richColumns === true ? array_values(array_filter($posters, $maySeeNotice)) : $posters;
// 🔒 #1257 PE: a notice built from an event the board's audience may not see is not listed (counted in a note).
$unseenByAudience = NoticeboardEvents::forBoardAudience($mysqli, $siteId, $posters);
$posters          = $unseenByAudience['rows'];

// 📌 #1257 (P5): the notices are listed board by board, so a person looking for one finds it under its own
//    board, and a board that is not on the public website says so once instead of on every notice. A notice with
//    no board number is on the default board (NoticeboardBoards::boardWhere() is where that rule lives).
$groups = [];
if ($richColumns === true) {
    $boardNames = [];
    $defaultId  = NoticeboardBoards::defaultBoardId($mysqli, $siteId);
    foreach (\Portal\Core\NoticeboardManage::allBoardsWithArchived($mysqli, $siteId) as $b) {
        $boardNames[(int) $b['boardID']] = $b;
    }
    foreach ($posters as $p) {
        $bid = $p['boardID'] === null ? (int) $defaultId : (int) $p['boardID'];
        $groups[$bid]['rows'][] = $p;
    }
    foreach ($groups as $bid => $g) {
        $b = $boardNames[$bid] ?? null;
        $groups[$bid]['name']   = $b === null ? 'Noticeboard' : (string) $b['name'];
        $groups[$bid]['onDoor'] = $b !== null && (int) $b['onPublicDoor'] === 1 && (int) $b['isArchived'] === 0 && (string) $b['audience'] === 'members';
        $groups[$bid]['sort']   = $b === null ? 9999 : ((int) $b['isDefault'] === 1 ? -1 : (int) $b['sortOrder']);
    }
    uasort($groups, static fn (array $a, array $b): int => [$a['sort'], $a['name']] <=> [$b['sort'], $b['name']]);
} elseif ($posters !== []) {
    $groups[0] = ['name' => 'Noticeboard', 'onDoor' => true, 'rows' => $posters, 'sort' => 0];
}

// Which of them are on the public website today: the website's own ticks and days, then the ONE
// live rule the door applies (not a draft, inside its show days, not ended, a filler notice only while
// its board has nothing live) — asked of the rule itself, never worked out again here.
$onToday = NoticeboardSchedule::publicTodayIds($mysqli, $siteId);

$pageTitle   = 'Noticeboard: public website';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Public website' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3">
    <h1 class="h3 mb-2"><i class="fa-solid fa-globe me-2"></i>Noticeboard: which posters are on the public website</h1>
    <?php if ($unseenByAudience['hidden'] > 0): ?>
        <p class="small text-muted">Hidden: <?php echo (int) $unseenByAudience['hidden']; ?> notice(s) built from an event this board's audience may not see.</p>
    <?php endif; ?>
    <p class="text-muted">
        A poster is on your organisation's public website only while <strong>Show on the public website</strong> is
        ticked and today is between its optional first and last day (both days count; an empty date means no limit;
        the dates follow your organisation's calendar). A one-off notice also comes off the website once its own day
        has passed. Every poster starts off the website, including new ones.
        <?php if ($mayEdit === false): ?>
            You can see each poster's setting here; only an administrator of this organisation, or somebody given
            &ldquo;Choose what appears on the public website&rdquo; on the Roles page, can change it.
        <?php endif; ?>
    </p>

    <?php if (isset($_SESSION['flash_msg']) === true): ?>
        <div class="alert alert-<?php echo $esc((string) ($_SESSION['flash_type'] ?? 'info')); ?>" role="alert"><?php echo $esc((string) $_SESSION['flash_msg']); ?></div>
        <?php unset($_SESSION['flash_msg'], $_SESSION['flash_type']); ?>
    <?php endif; ?>

    <?php if ($posters === []): ?>
        <p>There are no posters on the noticeboard yet.</p>
    <?php else: ?>
        <?php foreach ($groups as $group): ?>
        <?php if (count($groups) > 1 || $group['onDoor'] === false): ?>
            <h2 class="h6 mt-4"><?php echo $esc($group['name']); ?></h2>
            <?php if ($group['onDoor'] === false): ?>
                <p class="small text-muted">This noticeboard is not on the public website (its settings page says whether it may be, and only a board open to every member can be), so none of its notices can appear there.</p>
            <?php endif; ?>
        <?php endif; ?>
        <div class="portal-data-list">
            <?php foreach ($group['rows'] as $p): ?>
                <?php
                $pid  = (int) $p['posterID'];
                $when = NoticeboardPosters::whenWords($p, $richColumns === true ? $orgZone : null);
                $when = $when !== '' ? $when : 'No date';
                $on   = (int) $p['showOnWebsite'] === 1;
                // Ended by the same rule the board and the door use (an overnight one-off is not over
                // until the morning); before migration 496 only the old "its day has passed" test exists.
                $passed = $richColumns === true
                    ? ((int) ($p['isFallback'] ?? 0) === 0 && NoticeboardSchedule::state($p, $orgZone)['ended'] === true)
                    : ($p['scheduleType'] === 'once' && (string) ($p['eventDate'] ?? '') !== '' && (string) $p['eventDate'] < $today);
                $isDraft    = $richColumns === true && (int) ($p['isDraft'] ?? 0) === 1;
                $isFallback = $richColumns === true && (int) ($p['isFallback'] ?? 0) === 1;
                ?>
                <div class="portal-data-row" id="poster-<?php echo $pid; ?>">
                    <div class="portal-data-row-main">
                        <strong><?php echo $esc((string) $p['title']); ?></strong>
                        <div class="text-muted small"><?php echo $esc($when); ?></div>
                        <div class="small mt-1" data-poster-state="<?php echo $pid; ?>">
                            <?php if (isset($onToday[$pid]) === true): ?>
                                <span class="badge text-bg-success">On the public website today</span>
                            <?php elseif ($on === true && $group['onDoor'] === false): ?>
                                <span class="badge text-bg-secondary">Ticked, but its noticeboard is not on the public website</span>
                            <?php elseif ($on === true && $isDraft === true): ?>
                                <span class="badge text-bg-secondary">Ticked, but it is still a draft</span>
                            <?php elseif ($on === true && $isFallback === true): ?>
                                <span class="badge text-bg-secondary">Ticked, but a filler notice shows only while its board has nothing else live</span>
                            <?php elseif ($on === true && $passed === true): ?>
                                <span class="badge text-bg-secondary">Ticked, but its date has passed</span>
                            <?php elseif ($on === true): ?>
                                <span class="badge text-bg-secondary">Ticked, but not today (outside its dates)</span>
                            <?php else: ?>
                                <span class="badge text-bg-light border">Not on the public website</span>
                            <?php endif; ?>
                        </div>
                        <?php if ($mayEdit === true): ?>
                            <form method="post" action="<?php echo $esc($self); ?>" class="row g-2 align-items-end mt-1">
                                <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                                <input type="hidden" name="posterID" value="<?php echo $pid; ?>">
                                <input type="hidden" name="websiteFields" value="1">
                                <div class="col-12 col-md-4">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="showOnWebsite" value="1" id="show-<?php echo $pid; ?>"<?php echo $on === true ? ' checked' : ''; ?>>
                                        <label class="form-check-label" for="show-<?php echo $pid; ?>">Show on the public website</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="form-label small mb-0" for="from-<?php echo $pid; ?>">From</label>
                                    <input class="form-control form-control-sm" type="date" name="websiteFrom" id="from-<?php echo $pid; ?>" value="<?php echo $esc((string) ($p['websiteFrom'] ?? '')); ?>">
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="form-label small mb-0" for="until-<?php echo $pid; ?>">Until</label>
                                    <input class="form-control form-control-sm" type="date" name="websiteUntil" id="until-<?php echo $pid; ?>" value="<?php echo $esc((string) ($p['websiteUntil'] ?? '')); ?>">
                                </div>
                                <div class="col-12 col-md-2">
                                    <button type="submit" class="btn btn-primary btn-sm w-100">Save</button>
                                </div>
                            </form>
                        <?php else: ?>
                            <div class="small text-muted">
                                <?php echo $on === true ? 'Ticked to show on the public website' : 'Not ticked to show on the public website'; ?><?php
                                $from  = (string) ($p['websiteFrom'] ?? '');
                                $until = (string) ($p['websiteUntil'] ?? '');
                                if ($from !== '' || $until !== '') {
                                    $day = static fn (string $d): string => $d !== '' ? I18n::formatClockDateTime($d . ' 00:00', 'j M Y') : 'no limit';
                                    echo $esc(' (from ' . $day($from) . ' until ' . $day($until) . ')');
                                }
                                ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
