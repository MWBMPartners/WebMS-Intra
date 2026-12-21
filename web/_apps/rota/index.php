<?php
// Path: public_html/rota/index.php
/**
 * -----------------------------------------------------------------------------
 * Rota — Member View 🗓️
 * -----------------------------------------------------------------------------
 * My upcoming duties + full roster for the next N weeks.
 *
 * @package   Portal\Rota
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/256
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\RotaFeed;
use Portal\Core\RotaSwaps;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$db     = App::db();
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
// 🔢 How many weeks to show: 1 to 12. A value that is not plain text (?weeks[]=1)
//    is ignored rather than allowed to throw.
$weeksRaw = $_GET['weeks'] ?? '';
$weeks    = max(1, min(12, is_string($weeksRaw) === true && $weeksRaw !== '' ? (int) $weeksRaw : 8));
$hasFeedLink = RotaFeed::exists($db, $siteId, $userId);
// 🕰️ "UPCOMING" IS DECIDED ON THE ORGANISATION'S CALENDAR (#987).
//    A duty's `slotDate` is a DATE on the organisation's own calendar, never a
//    moment. Both lists below used to ask `s.slotDate >= CURDATE()`, and
//    `CURDATE()` is the DATABASE SERVER's date in the server's own zone --
//    whatever the database host happens to be set to. So around midnight an
//    organisation ahead of the server (Auckland on a UTC host, say) still saw
//    yesterday's duties as upcoming for up to half a day, and one behind it
//    (New York) lost today's duties hours before its day was over. The same
//    fault #783 fixed for room bookings.
//
//    Today is now asked of `RotaSwaps::today()`, the ONE place the Duty Roster
//    works out the organisation's date (the swap rules already use it to
//    decide whether a duty has passed), and bound as text. Both sides are
//    dates on one calendar, so comparing them as text is exact and no moment
//    is made.
//
//    The end of the window is counted from that same date. Whole weeks are
//    added to a bare date in UTC on purpose: UTC has no clock changes, so
//    "+8 weeks" is always exactly 56 calendar days (#777's lesson).
$fromDate = RotaSwaps::today($siteId);
$endDate  = (new \DateTimeImmutable($fromDate, new \DateTimeZone('UTC')))->modify('+' . $weeks . ' weeks')->format('Y-m-d');

// 🪞 My upcoming duties (next 8 weeks, ascending)
$mySlots = [];
$stmt = $db->prepare(
    'SELECT `s`.`slotID`, `s`.`slotDate`, `s`.`startTime`, `s`.`endTime`, `s`.`notes`, '
    . '       `r`.`name` AS `roleName`, `r`.`colorHex` '
    . 'FROM `tblRotaSlot` `s` '
    . 'JOIN `tblRotaRoleType` `r` ON `r`.`roleTypeID` = `s`.`roleTypeID` '
    . 'WHERE `s`.`siteID` = ? AND `s`.`assignedToID` = ? AND `s`.`slotDate` >= ? AND `s`.`slotDate` <= ? '
    . 'ORDER BY `s`.`slotDate`, `s`.`startTime`'
);
if ($stmt !== false) {
    $stmt->bind_param('iiss', $siteId, $userId, $fromDate, $endDate);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $mySlots[] = $r;
    }
    $stmt->close();
}

// 🪞 Full roster grouped by date for the same window
$roster = [];
$stmt = $db->prepare(
    'SELECT `s`.`slotID`, `s`.`slotDate`, `s`.`startTime`, `s`.`endTime`, `s`.`assignedToID`, '
    . '       `r`.`name` AS `roleName`, `r`.`colorHex`, '
    . '       `u`.`fullName` AS `assigneeName` '
    . 'FROM `tblRotaSlot` `s` '
    . 'JOIN `tblRotaRoleType` `r` ON `r`.`roleTypeID` = `s`.`roleTypeID` '
    . 'LEFT JOIN `tblUsers` `u` ON `u`.`userID` = `s`.`assignedToID` '
    . 'WHERE `s`.`siteID` = ? AND `s`.`slotDate` >= ? AND `s`.`slotDate` <= ? '
    . 'ORDER BY `s`.`slotDate`, `r`.`name`, `s`.`startTime`'
);
if ($stmt !== false) {
    $stmt->bind_param('iss', $siteId, $fromDate, $endDate);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $roster[$r['slotDate']][] = $r;
    }
    $stmt->close();
}

// 🔁 Swap requests (#657): those waiting for ME to answer, open ones anybody
//    may take, and the ones I made. Until #657 nothing drew a screen from
//    `tblRotaSwapRequest`, so a request could never be answered. Which
//    requests may be answered, and how, is `RotaSwaps::whyNotAllowed()`; the
//    buttons below are drawn from the same lists `respond()` judges, and
//    `respond()` asks again under a lock, so a stale page cannot do harm.
$swaps = RotaSwaps::forPage($db, $siteId, $userId);
// The SAME date the two lists above were drawn from (#987), never asked a
// second time: two reads either side of midnight could otherwise list a duty
// as upcoming and then judge it as already past on one page.
$swapToday   = $fromDate;
$openAllowed = (string) (App::settings()['rota']['allow_open_swap'] ?? '1') === '1';

/**
 * Why `$action` would be refused for this row, or '' — asked of the SAME rule
 * `respond()` asks under its lock, so the page never offers a button the
 * handler would refuse on the facts the page was drawn from. (The facts can
 * still change before the button is pressed; the locked answer counts.)
 */
$whyNot = static function (array $w, string $action) use ($userId, $swapToday, $openAllowed): string {
    return RotaSwaps::whyNotAllowed(RotaSwaps::factsFrom($w), $userId, $action, $swapToday, $openAllowed);
};

// The answer to the last thing this person did here (set by swap.php and
// swap-respond.php, which redirect back to this page).
$rotaFlash     = is_string($_SESSION['rota_flash'] ?? null) === true ? $_SESSION['rota_flash'] : '';
$rotaFlashType = is_string($_SESSION['rota_flash_type'] ?? null) === true ? $_SESSION['rota_flash_type'] : 'info';
unset($_SESSION['rota_flash'], $_SESSION['rota_flash_type']);
if (in_array($rotaFlashType, ['success', 'warning', 'danger', 'info'], true) === false) {
    $rotaFlashType = 'info';
}

/** One duty in words: "Sound desk — Sunday 15 November 2026, 10:00–12:00". */
$dutyText = static function (array $w): string {
    $text = (string) $w['roleName'] . ' — ' . RotaSwaps::dateWords((string) $w['slotDate']);
    if ($w['startTime'] !== null) {
        $text .= ', ' . substr((string) $w['startTime'], 0, 5);
        if ($w['endTime'] !== null) {
            $text .= '–' . substr((string) $w['endTime'], 0, 5);
        }
    }

    return $text;
};

/**
 * A duty's date in words: "Saturday, 19 December 2026". The one way this page
 * writes a day, for the member's own duties and for the full roster. The date
 * has no time or zone of its own, so it is read and written in UTC.
 */
$dayWords = static function (string $slotDate): string {
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $slotDate, new \DateTimeZone('UTC'));

    return $day === false ? $slotDate : $day->format('l, j F Y');
};

$pageTitle   = 'Duty Roster';
$pageSection = 'rota';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Duty Roster' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf       = Auth::csrfToken();
$respondUrl = Site::url('rota/swap-respond');
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-calendar-week me-2"></i>Duty Roster</h1>
        <p class="text-secondary mb-0">Your upcoming duties + full roster for the next <?php echo $weeks; ?> weeks.</p>
    </div>
    <?php if (App::isAdmin() === true): ?>
        <a href="<?php echo htmlspecialchars(Site::url('rota/manage'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-screwdriver-wrench me-1"></i>Manage</a>
    <?php endif; ?>
</div>

<form method="get" action="<?php echo htmlspecialchars(Site::url('rota'), ENT_QUOTES, 'UTF-8'); ?>" class="d-flex flex-wrap gap-2 align-items-center mb-3" data-rota-weeks-form>
    <label for="rota-weeks" class="small mb-0">Show</label>
    <select name="weeks" id="rota-weeks" class="form-select form-select-sm w-auto" data-portal-submit-on-change>
        <?php for ($w = 1; $w <= 12; $w++): ?>
            <option value="<?php echo $w; ?>"<?php echo $w === $weeks ? ' selected' : ''; ?>><?php echo $w; ?> <?php echo $w === 1 ? 'week' : 'weeks'; ?></option>
        <?php endfor; ?>
    </select>
    <noscript><button type="submit" class="btn btn-sm btn-outline-secondary">Show</button></noscript>
</form>

<?php if ($rotaFlash !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($rotaFlashType, ENT_QUOTES, 'UTF-8'); ?>" role="status"><?php echo htmlspecialchars($rotaFlash, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<?php if (count($swaps['forMe']) > 0 || count($swaps['open']) > 0): ?>
<div class="card mb-4" id="swap-requests-for-me">
    <div class="card-body">
        <h2 class="h5"><i class="fa-solid fa-arrows-rotate me-1"></i>Swap requests for you</h2>
        <?php
        // 🗣️ No promise that anybody is e-mailed: whether the asker is sent
        //    one depends on their own choices and the mail route, which this
        //    page cannot know (the rule in RotaSwaps' docblock, #657 round 3).
        ?>
        <p class="small text-muted">A request does not move the duty unless you accept it. If you accept, the duty becomes yours.</p>
        <div class="portal-data-list">
            <?php foreach ($swaps['forMe'] as $w): ?>
                <div class="row py-2 align-items-center border-bottom" data-swap-for-me="<?php echo (int) $w['swapID']; ?>">
                    <div class="col-md-5">
                        <strong><?php echo htmlspecialchars($dutyText($w), ENT_QUOTES, 'UTF-8'); ?></strong>
                        <div class="small text-muted">Asked by <?php echo htmlspecialchars((string) ($w['askerName'] ?? 'a member'), ENT_QUOTES, 'UTF-8'); ?></div>
                        <?php if (trim((string) ($w['requestMessage'] ?? '')) !== ''): ?>
                            <div class="small">“<?php echo htmlspecialchars((string) $w['requestMessage'], ENT_QUOTES, 'UTF-8'); ?>”</div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-7">
                        <?php
                        $acceptWhy  = $whyNot($w, RotaSwaps::ACCEPT);
                        $declineWhy = $whyNot($w, RotaSwaps::DECLINE);
                        ?>
                        <?php if ($acceptWhy !== ''): ?>
                            <div class="small text-muted mb-1" data-swap-cannot-accept><?php echo htmlspecialchars(RotaSwaps::refusalWords($acceptWhy), ENT_QUOTES, 'UTF-8'); ?></div>
                        <?php endif; ?>
                        <?php if ($acceptWhy === '' || $declineWhy === ''): ?>
                        <form method="post" action="<?php echo htmlspecialchars($respondUrl, ENT_QUOTES, 'UTF-8'); ?>" class="d-flex flex-wrap gap-2 align-items-center">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="swapID" value="<?php echo (int) $w['swapID']; ?>">
                            <label class="visually-hidden" for="swap-reply-<?php echo (int) $w['swapID']; ?>">Reply (optional)</label>
                            <input type="text" name="responseMessage" id="swap-reply-<?php echo (int) $w['swapID']; ?>" class="form-control form-control-sm w-auto flex-grow-1" maxlength="500" placeholder="Reply (optional)">
                            <?php if ($acceptWhy === ''): ?>
                                <button type="submit" name="action" value="accept" class="btn btn-sm btn-success">Accept</button>
                            <?php endif; ?>
                            <?php if ($declineWhy === ''): ?>
                                <button type="submit" name="action" value="decline" class="btn btn-sm btn-outline-secondary">Decline</button>
                            <?php endif; ?>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php foreach ($swaps['open'] as $w): ?>
                <div class="row py-2 align-items-center border-bottom" data-swap-open="<?php echo (int) $w['swapID']; ?>">
                    <div class="col-md-5">
                        <strong><?php echo htmlspecialchars($dutyText($w), ENT_QUOTES, 'UTF-8'); ?></strong>
                        <div class="small text-muted">Open request from <?php echo htmlspecialchars((string) ($w['askerName'] ?? 'a member'), ENT_QUOTES, 'UTF-8'); ?> — anyone can cover</div>
                        <?php if (trim((string) ($w['requestMessage'] ?? '')) !== ''): ?>
                            <div class="small">“<?php echo htmlspecialchars((string) $w['requestMessage'], ENT_QUOTES, 'UTF-8'); ?>”</div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-7">
                        <?php $takeWhy = $whyNot($w, RotaSwaps::ACCEPT); ?>
                        <?php if ($takeWhy !== ''): ?>
                            <div class="small text-muted" data-swap-cannot-accept><?php echo htmlspecialchars(RotaSwaps::refusalWords($takeWhy), ENT_QUOTES, 'UTF-8'); ?></div>
                        <?php else: ?>
                        <form method="post" action="<?php echo htmlspecialchars($respondUrl, ENT_QUOTES, 'UTF-8'); ?>" class="d-flex flex-wrap gap-2 align-items-center">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="swapID" value="<?php echo (int) $w['swapID']; ?>">
                            <button type="submit" name="action" value="accept" class="btn btn-sm btn-success">Take this duty</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (count($swaps['mine']) > 0): ?>
<div class="card mb-4" id="swap-requests-mine">
    <div class="card-body">
        <h2 class="h5"><i class="fa-solid fa-paper-plane me-1"></i>Swap requests you made</h2>
        <div class="portal-data-list">
            <?php foreach ($swaps['mine'] as $w): ?>
                <?php
                // 🗣️ What happened, in words, and where the duty is NOW. The
                //    second half is `RotaSwaps::whereDutyIsNow()`, built from
                //    the duty's row as THIS page read it a moment ago — the one
                //    place a sentence says where a duty is (#657 round 4). It
                //    used to say "the duty is still yours" after every decline,
                //    which was untrue once an administrator had moved the duty
                //    while the request waited.
                $status   = (string) $w['status'];
                $nowWords = RotaSwaps::whereDutyIsNow(
                    $w['assignedToID'] === null ? null : (int) $w['assignedToID'],
                    trim((string) ($w['holderName'] ?? '')),
                    $userId
                );
                if ($status === 'pending') {
                    $statusWords = $w['targetUserID'] === null
                        ? 'Waiting — open to anyone'
                        : 'Waiting for ' . (string) ($w['targetName'] ?? 'the member you asked') . ' to answer';
                } elseif ($status === 'accepted') {
                    $statusWords = 'Accepted. ' . $nowWords;
                } elseif ($status === 'declined') {
                    $statusWords = 'Declined by ' . (string) ($w['targetName'] ?? 'the member you asked') . '. ' . $nowWords;
                } else {
                    $statusWords = 'Withdrawn or no longer needed. ' . $nowWords;
                }
                ?>
                <div class="row py-2 align-items-center border-bottom" data-swap-mine="<?php echo (int) $w['swapID']; ?>" data-swap-status="<?php echo htmlspecialchars($status, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="col-md-5"><strong><?php echo htmlspecialchars($dutyText($w), ENT_QUOTES, 'UTF-8'); ?></strong></div>
                    <div class="col-md-5 small">
                        <?php echo htmlspecialchars($statusWords, ENT_QUOTES, 'UTF-8'); ?>
                        <?php if (trim((string) ($w['responseMessage'] ?? '')) !== ''): ?>
                            <div>“<?php echo htmlspecialchars((string) $w['responseMessage'], ENT_QUOTES, 'UTF-8'); ?>”</div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-2 text-end">
                        <?php if ($status === 'pending'): ?>
                            <form method="post" action="<?php echo htmlspecialchars($respondUrl, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="swapID" value="<?php echo (int) $w['swapID']; ?>">
                                <button type="submit" name="action" value="withdraw" class="btn btn-sm btn-outline-secondary">Withdraw</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="card mb-4" id="rota-calendar-link">
    <div class="card-body">
        <h2 class="h5"><i class="fa-solid fa-calendar-arrow-down me-1"></i>My duties in my own calendar</h2>
        <p class="small text-muted">Get your duties (from a month ago to a year ahead) in Google, Apple or Outlook Calendar through a private link. Anyone who has the link can see your duties, so keep it to yourself. The link is shown once, when you make it; making a new one stops the old one.</p>
        <form method="post" action="<?php echo htmlspecialchars(Site::url('rota/feed-save'), ENT_QUOTES, 'UTF-8'); ?>" class="d-flex flex-wrap gap-2">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <button type="submit" name="action" value="make" class="btn btn-primary btn-sm"><?php echo $hasFeedLink === true ? 'Make a new link (stops the old one)' : 'Make my link'; ?></button>
            <?php if ($hasFeedLink === true): ?>
                <button type="submit" name="action" value="stop" class="btn btn-outline-danger btn-sm" data-confirm="Stop your duties calendar link? A calendar using it will stop updating." data-confirm-destructive="true">Stop my link</button>
            <?php endif; ?>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5"><i class="fa-solid fa-user-check me-1"></i>My upcoming duties</h2>
        <?php if (count($mySlots) === 0): ?>
            <p class="text-muted mb-0">You have no duties scheduled in the next <?php echo $weeks; ?> weeks.</p>
        <?php else: ?>
            <div class="portal-data-list">
                <?php foreach ($mySlots as $s): ?>
                    <div class="row py-2 align-items-center border-bottom">
                        <div class="col-md-3"><strong><?php echo htmlspecialchars($dayWords((string) $s['slotDate']), ENT_QUOTES, 'UTF-8'); ?></strong></div>
                        <div class="col-md-3">
                            <span class="badge" style="background:<?php echo htmlspecialchars((string) $s['colorHex'], ENT_QUOTES, 'UTF-8'); ?>;color:#fff;">
                                <?php echo htmlspecialchars((string) $s['roleName'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </div>
                        <div class="col-md-3 text-muted small">
                            <?php
                            $time = $s['startTime'] !== null
                                ? substr((string) $s['startTime'], 0, 5)
                                  . ($s['endTime'] !== null ? '–' . substr((string) $s['endTime'], 0, 5) : '')
                                : 'All day';
                            echo htmlspecialchars($time, ENT_QUOTES, 'UTF-8');
                            ?>
                        </div>
                        <div class="col-md-3 text-end">
                            <a href="<?php echo htmlspecialchars(Site::url('rota/swap'), ENT_QUOTES, 'UTF-8'); ?>?slot=<?php echo (int) $s['slotID']; ?>" class="btn btn-sm btn-outline-secondary">Request swap</a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <h2 class="h5"><i class="fa-solid fa-people-group me-1"></i>Full roster</h2>
        <?php if (count($roster) === 0): ?>
            <p class="text-muted mb-0">No duties scheduled. <?php if (App::isAdmin() === true): ?>Go to <a href="<?php echo htmlspecialchars(Site::url('rota/manage'), ENT_QUOTES, 'UTF-8'); ?>">manage</a> to add some.<?php endif; ?></p>
        <?php else: ?>
            <?php foreach ($roster as $date => $slots): ?>
                <h3 class="h6 mt-3"><?php echo htmlspecialchars($dayWords((string) $date), ENT_QUOTES, 'UTF-8'); ?></h3>
                <div class="portal-data-list">
                    <?php foreach ($slots as $s): ?>
                        <div class="row py-1 border-bottom small">
                            <div class="col-md-4">
                                <span class="badge" style="background:<?php echo htmlspecialchars((string) $s['colorHex'], ENT_QUOTES, 'UTF-8'); ?>;color:#fff;">
                                    <?php echo htmlspecialchars((string) $s['roleName'], ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                            </div>
                            <div class="col-md-3 text-muted">
                                <?php
                                $time = $s['startTime'] !== null
                                    ? substr((string) $s['startTime'], 0, 5)
                                      . ($s['endTime'] !== null ? '–' . substr((string) $s['endTime'], 0, 5) : '')
                                    : '';
                                echo htmlspecialchars($time, ENT_QUOTES, 'UTF-8');
                                ?>
                            </div>
                            <div class="col-md-5">
                                <?php if ($s['assignedToID'] === null): ?>
                                    <span class="text-warning"><i class="fa-solid fa-circle-question me-1"></i>Unfilled</span>
                                <?php else: ?>
                                    <?php echo htmlspecialchars((string) ($s['assigneeName'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
