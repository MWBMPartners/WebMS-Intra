<?php
// Path: _apps/noticeboard/schedule.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — the full schedule of one notice ⏰ (#1257, PS, D-269, D-270)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/schedule?notice=<number>. One page, both ways: it draws
 * the form and it receives it (like `website.php`).
 *
 * WHY A PAGE OF ITS OWN. The board's own editor is a generated script with two
 * simple choices (a one-off date, or every week on a day) and no room for the
 * rest. Those two stay. Everything else lives here: an end time, "all day",
 * repeats every N days or weeks or months or years, "the 2nd Tuesday", an end
 * on a date or after N times, skipped dates, and a run of consecutive days with
 * a daily time window and days or dates left out. A notice with such a
 * schedule is still ONE card on every surface (D-270); this page lists its
 * coming dates only so the person can check what they asked for.
 *
 * EVERY JUDGEMENT IS `NoticeboardSchedule`'s. This page only draws the form and
 * hands the answers over; it never turns a typed date or time into a moment.
 * Saving is guarded the way the board's own save is: the notice is read under a
 * lock inside the transaction, it must belong to a board this person may edit,
 * and the version (`revision`) they were looking at must still be the stored
 * one, so two people cannot overwrite each other without being told.
 *
 * WHO. Whoever may add and change notices on the notice's board
 * (`NoticeboardBoards::mayEditNotices()`: an administrator, a holder of the
 * "manage every noticeboard" capability, or a manager named for that board).
 * Anybody else gets the same plain "not found" an unknown number gets.
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\EventRecurrence;
use Portal\Core\I18n;
use Portal\Core\InstallationSettings;
use Portal\Core\Logger;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardEvents;
use Portal\Core\NoticeboardSchedule;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$siteId   = Site::id();
$userId   = NoticeboardBoards::sessionViewerId();
$self     = Site::url('noticeboard/schedule');
$esc      = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$notFound = static function (): never {
    http_response_code(404);
    exit('Notice not found');
};

if (NoticeboardBoards::ready($mysqli) === false) {
    $notFound();   // before migration 496 there are no schedule columns to set
}

// 🔎 Which notice: a whole number of one to nine digits, of THIS organisation, not removed.
$rawNumber = $_POST['notice'] ?? $_GET['notice'] ?? '';
if (is_string($rawNumber) === false || preg_match('/^\d{1,9}$/', $rawNumber) !== 1) {
    $notFound();
}
$posterId = (int) $rawNumber;

$columns = '`posterID`, `boardID`, `title`, `scheduleType`, `eventDate`, `weekday`, `eventTime`, `endTime`, `isAllDay`, `scheduleRule`, `revision`, `eventID`';
$read = static function (bool $lock) use ($mysqli, $posterId, $siteId, $columns): ?array {
    $stmt = $mysqli->prepare('SELECT ' . $columns . ' FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ? AND `isDeleted` = 0' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->bind_param('ii', $posterId, $siteId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row;
};
$row = $read(false);
// 🔒 #1257 PE: a notice built from an event this board's audience may not see is not opened here.
if ($row !== null && NoticeboardEvents::forBoardAudience($mysqli, $siteId, [$row])['rows'] === []) {
    $row = null;
}
if ($row === null) {
    $notFound();
}
// A notice with no board number belongs to the default board (on purpose, D-268).
$board = NoticeboardBoards::boardFor($mysqli, $siteId, $row['boardID'] === null ? null : (string) $row['boardID']);
if ($board === null || NoticeboardBoards::mayEditNotices($mysqli, $userId, $siteId, $board) === false) {
    $notFound();   // the same answer for "no such notice" and "not yours to change"
}
$boardQuery = (int) $board['isDefault'] === 1 ? '' : '?board=' . (int) $board['boardID'];
$zone  = Site::timezone($siteId);
$limits = EventRecurrence::limitsFrom($SETTINGS ?? [], InstallationSettings::layer());
$today = substr(I18n::wallClockNow(new \DateTimeZone($zone)), 0, 10);

/**
 * What the form shows for a stored schedule, in the form's own field names.
 *
 * @return array<string,mixed>
 */
$prefill = static function (array $r) use ($today): array {
    $clock = static fn (mixed $v): string => $v === null ? '' : substr((string) $v, 0, 5);
    $in = ['when' => 'once', 'date' => (string) ($r['eventDate'] ?? ''), 'time' => $clock($r['eventTime']), 'endTime' => $clock($r['endTime']),
        'allDay' => (int) $r['isAllDay'] === 1 ? '1' : '', 'startDate' => $today, 'frequency' => 'weekly', 'interval' => 1, 'weekdays' => [],
        'monthlyMode' => 'day', 'weekOfMonth' => '1', 'endType' => 'never', 'endDate' => '', 'endCount' => '10', 'skipDates' => '',
        'from' => $today, 'to' => $today, 'excludeWeekdays' => [], 'excludeDates' => ''];
    if ((string) $r['scheduleType'] === 'weekly' && $r['weekday'] !== null) {
        $in['when'] = 'repeat';
        $in['weekdays'] = [(string) (int) $r['weekday']];
    }
    $rule = NoticeboardSchedule::ruleFrom($r['scheduleRule'] === null ? null : (string) $r['scheduleRule']);
    if ($rule !== null && $rule['kind'] === 'range') {
        $in['when'] = 'range';
        $in['from'] = $rule['from'];
        $in['to'] = $rule['to'];
        $in['excludeWeekdays'] = array_map('strval', $rule['excludeWeekdays']);
        $in['excludeDates'] = implode("\n", $rule['excludeDates']);
    } elseif ($rule !== null) {
        $in['when'] = 'repeat';
        $in['startDate'] = $rule['startDate'];
        $in['frequency'] = $rule['frequency'];
        $in['interval'] = $rule['interval'];
        $in['weekdays'] = array_map('strval', $rule['weekdays'] ?? []);
        $in['monthlyMode'] = $rule['monthlyMode'] ?? 'day';
        $in['weekOfMonth'] = (string) ($rule['weekOfMonth'] ?? 1);
        $in['endType'] = $rule['endType'];
        $in['endDate'] = (string) ($rule['endDate'] ?? '');
        $in['endCount'] = (string) ($rule['endCount'] ?? 10);
        $in['skipDates'] = implode("\n", $rule['skipDates']);
    }

    return $in;
};
$in      = $prefill($row);
$problem = $row['eventID'] !== null ? NoticeboardEvents::ownedWords() : '';
$preview = null;
$info    = '';

// =============================================================================
// 💾 Receiving the form
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $problem = 'The form had expired. Nothing was saved. Please try again.';
    } else {
        // Only the fields the schedule form draws are read; everything else in the post is ignored.
        $in = array_merge($in, array_intersect_key($_POST, array_flip([
            'when', 'date', 'time', 'endTime', 'allDay', 'startDate', 'frequency', 'interval', 'weekdays', 'monthlyMode',
            'weekOfMonth', 'endType', 'endDate', 'endCount', 'skipDates', 'from', 'to', 'excludeWeekdays', 'excludeDates',
        ])));
        // An unticked box and an empty list are not sent at all; the form marks that it drew them.
        if (array_key_exists('allDay', $_POST) === false) {
            $in['allDay'] = '';
        }
        foreach (['weekdays', 'excludeWeekdays'] as $listField) {
            if (array_key_exists($listField, $_POST) === false) {
                $in[$listField] = [];
            }
        }
        $judged = NoticeboardSchedule::judge($in, $limits);
        if (isset($judged['error']) === true) {
            $problem = $judged['error'];
        } else {
            $v = $judged['values'];
            $shown = array_merge($row, ['scheduleType' => $v['scheduleType'], 'eventDate' => $v['eventDate'], 'weekday' => null,
                'eventTime' => $v['eventTime'], 'endTime' => $v['endTime'], 'isAllDay' => $v['isAllDay'], 'scheduleRule' => $v['scheduleRule']]);
            if (($_POST['action'] ?? '') === 'save') {
                $revision = (is_string($_POST['revision'] ?? null) === true && preg_match('/^\d{1,9}$/', $_POST['revision']) === 1) ? (int) $_POST['revision'] : 0;
                $refusal  = '';
                $mysqli->begin_transaction();
                try {
                    // 🔒 Read again under a lock, inside the transaction that writes.
                    $locked = $read(true);
                    if ($locked === null) {
                        $refusal = 'This notice was removed by someone else.';
                    } elseif ($locked['eventID'] !== null) {
                        // 📅 #1257 PE: the schedule of an event's notice is the event's own.
                        $refusal = NoticeboardEvents::ownedWords();
                    } elseif ((int) $locked['revision'] !== $revision) {
                        $refusal = 'Someone else changed this notice since you opened this page, so nothing was saved. Reload the page to see their version.';
                    } else {
                        $upd = $mysqli->prepare(
                            'UPDATE `tblNoticeboardPosters` SET `scheduleType` = ?, `eventDate` = ?, `weekday` = NULL, `eventTime` = ?, `endTime` = ?, '
                            . '`isAllDay` = ?, `scheduleRule` = ?, `updatedByID` = ?, `revision` = `revision` + 1 '
                            . 'WHERE `posterID` = ? AND `siteID` = ? AND `isDeleted` = 0 AND `revision` = ?'
                        );
                        $upd->bind_param('ssssisiiii', $v['scheduleType'], $v['eventDate'], $v['eventTime'], $v['endTime'], $v['isAllDay'],
                            $v['scheduleRule'], $userId, $posterId, $siteId, $revision);
                        $upd->execute();
                        $changed = $upd->affected_rows;
                        $upd->close();
                        if ($changed !== 1) {
                            $refusal = 'Someone else changed this notice since you opened this page, so nothing was saved. Reload the page to see their version.';
                        }
                    }
                    if ($refusal !== '') {
                        $mysqli->rollback();
                    } else {
                        $mysqli->commit();
                    }
                } catch (\Throwable $e) {
                    try {
                        $mysqli->rollback();
                    } catch (\Throwable $ignored) {
                    }
                    throw $e;
                }
                if ($refusal !== '') {
                    $problem = $refusal;
                } else {
                    // Numbers and fixed words only: the notice's own title is not copied into the log.
                    Logger::activity('NoticeboardScheduleChanged', 'Notice #' . $posterId . ' schedule set to "' . $v['scheduleType'] . '".', $userId > 0 ? $userId : null);
                    $_SESSION['flash_msg']  = 'The schedule was saved.';
                    $_SESSION['flash_type'] = 'success';
                    header('Location: ' . $self . '?notice=' . $posterId);
                    exit();
                }
            } else {
                // 👀 Preview: nothing is written.
                $info    = 'This is a preview. Nothing has been saved yet.';
                $preview = [
                    'when'  => NoticeboardSchedule::whenLabel($shown, $zone, ', '),
                    'dates' => NoticeboardSchedule::datesOf($shown, $today, 8),
                    'ended' => NoticeboardSchedule::state($shown, $zone)['ended'] === true,
                ];
            }
        }
    }
}

// =============================================================================
// 📖 What to draw
// =============================================================================
$days = ['1' => 'Monday', '2' => 'Tuesday', '3' => 'Wednesday', '4' => 'Thursday', '5' => 'Friday', '6' => 'Saturday', '0' => 'Sunday'];
$val  = static fn (string $k): string => is_scalar($in[$k] ?? null) ? (string) $in[$k] : '';
$list = static fn (string $k): array => is_array($in[$k] ?? null) ? array_map('strval', $in[$k]) : [];
$text = static fn (string $k): string => is_array($in[$k] ?? null) ? implode("\n", array_map('strval', $in[$k])) : $val($k);
$nonce = App::cspNonce();
$current = NoticeboardSchedule::whenLabel($row, $zone, ', ');
$pageTitle   = 'Notice schedule';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard') . $boardQuery, 'Schedule' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 52rem;">
    <h1 class="h3 mb-1"><i class="fa-solid fa-calendar-days me-2"></i>When is this notice?</h1>
    <p class="text-muted mb-3"><strong><?php echo $esc((string) $row['title']); ?></strong><?php echo $current !== '' ? ' &middot; now: ' . $esc($current) : ''; ?></p>

    <p class="small text-muted">
        The times are on your organisation's own clock (<?php echo $esc($zone); ?>). A notice that repeats, or runs over
        several days, is still <strong>one</strong> card on the board and on the public website: it shows its next date.
        Once its last date has passed it comes off the board and the public website by itself; it is not deleted.
    </p>

    <?php if (isset($_SESSION['flash_msg']) === true): ?>
        <div class="alert alert-<?php echo $esc((string) ($_SESSION['flash_type'] ?? 'info')); ?>" role="status"><?php echo $esc((string) $_SESSION['flash_msg']); ?></div>
        <?php unset($_SESSION['flash_msg'], $_SESSION['flash_type']); ?>
    <?php endif; ?>
    <?php if ($problem !== ''): ?>
        <div class="alert alert-danger" role="alert"><?php echo $esc($problem); ?></div>
    <?php elseif ($info !== ''): ?>
        <div class="alert alert-info" role="status"><?php echo $esc($info); ?></div>
    <?php endif; ?>

    <?php if ($preview !== null): ?>
        <div class="card mb-3" data-schedule-preview>
            <div class="card-body">
                <div class="fw-semibold"><?php echo $esc($preview['when']); ?></div>
                <?php if ($preview['dates'] === []): ?>
                    <div class="text-muted small">No dates are left, so this notice would show as ended.</div>
                <?php else: ?>
                    <div class="small text-muted mt-1">Coming dates<?php echo count($preview['dates']) >= 8 ? ' (the first eight)' : ''; ?>:
                        <?php echo $esc(implode(', ', array_map(static fn (string $d): string => I18n::formatClockDateTime($d . ' 00:00', 'D j M Y'), $preview['dates']))); ?></div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?php echo $esc($self); ?>" class="vstack gap-3" data-schedule-form>
        <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
        <input type="hidden" name="notice" value="<?php echo $posterId; ?>">
        <input type="hidden" name="revision" value="<?php echo (int) $row['revision']; ?>">

        <fieldset>
            <legend class="h6">What kind of notice is it?</legend>
            <?php foreach (['once' => 'One date', 'repeat' => 'It repeats', 'range' => 'A run of days in a row'] as $k => $label): ?>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="when" id="when-<?php echo $k; ?>" value="<?php echo $k; ?>"<?php echo $val('when') === $k ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="when-<?php echo $k; ?>"><?php echo $esc($label); ?></label>
                </div>
            <?php endforeach; ?>
        </fieldset>

        <fieldset data-part="once">
            <legend class="h6">One date</legend>
            <label class="form-label" for="f-date">The day</label>
            <input class="form-control" type="date" name="date" id="f-date" value="<?php echo $esc($val('date')); ?>">
        </fieldset>

        <fieldset data-part="repeat">
            <legend class="h6">Repeats</legend>
            <div class="row g-2">
                <div class="col-12 col-md-4">
                    <label class="form-label" for="f-start">First date</label>
                    <input class="form-control" type="date" name="startDate" id="f-start" value="<?php echo $esc($val('startDate')); ?>">
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label" for="f-freq">How often</label>
                    <select class="form-select" name="frequency" id="f-freq">
                        <?php foreach (['daily' => 'Every day (or every N days)', 'weekdays' => 'Every weekday (Monday to Friday)', 'weekly' => 'Every week (on chosen days)', 'monthly' => 'Every month', 'yearly' => 'Every year'] as $k => $label): ?>
                            <option value="<?php echo $k; ?>"<?php echo $val('frequency') === $k ? ' selected' : ''; ?>><?php echo $esc($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label" for="f-int">Every how many (days, weeks, months or years)</label>
                    <input class="form-control" type="number" name="interval" id="f-int" min="1" max="<?php echo NoticeboardSchedule::MAX_INTERVAL; ?>" value="<?php echo $esc($val('interval') === '' ? '1' : $val('interval')); ?>">
                </div>
            </div>
            <div class="mt-2">
                <div class="form-label mb-1">On these days of the week (weekly repeats; none ticked means the first date's weekday)</div>
                <?php foreach ($days as $k => $name): ?>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="checkbox" name="weekdays[]" id="wd-<?php echo $k; ?>" value="<?php echo $k; ?>"<?php echo in_array((string) $k, $list('weekdays'), true) ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="wd-<?php echo $k; ?>"><?php echo $esc($name); ?></label>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="row g-2 mt-1">
                <div class="col-12 col-md-6">
                    <label class="form-label" for="f-mm">Monthly repeats</label>
                    <select class="form-select" name="monthlyMode" id="f-mm">
                        <option value="day"<?php echo $val('monthlyMode') === 'day' ? ' selected' : ''; ?>>On the same day of the month as the first date</option>
                        <option value="nth"<?php echo $val('monthlyMode') === 'nth' ? ' selected' : ''; ?>>On the same weekday, in a chosen week (for example the 2nd Tuesday)</option>
                    </select>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="f-wk">Which week of the month</label>
                    <select class="form-select" name="weekOfMonth" id="f-wk">
                        <?php foreach (['1' => '1st', '2' => '2nd', '3' => '3rd', '4' => '4th', '-1' => 'last'] as $k => $label): ?>
                            <option value="<?php echo $k; ?>"<?php echo $val('weekOfMonth') === (string) $k ? ' selected' : ''; ?>><?php echo $esc($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="row g-2 mt-1">
                <div class="col-12 col-md-4">
                    <label class="form-label" for="f-end">It ends</label>
                    <select class="form-select" name="endType" id="f-end">
                        <?php foreach (['never' => 'Never', 'on' => 'On a date', 'after' => 'After a number of times'] as $k => $label): ?>
                            <option value="<?php echo $k; ?>"<?php echo $val('endType') === $k ? ' selected' : ''; ?>><?php echo $esc($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label" for="f-enddate">Last date</label>
                    <input class="form-control" type="date" name="endDate" id="f-enddate" value="<?php echo $esc($val('endDate')); ?>">
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label" for="f-endcount">Number of times</label>
                    <input class="form-control" type="number" name="endCount" id="f-endcount" min="1" max="<?php echo (int) ($limits['occurrences'] ?? 200); ?>" value="<?php echo $esc($val('endCount')); ?>">
                </div>
            </div>
            <div class="mt-2">
                <label class="form-label" for="f-skip">Dates to skip (one per line, like 2027-03-14)</label>
                <textarea class="form-control" name="skipDates" id="f-skip" rows="3"><?php echo $esc($text('skipDates')); ?></textarea>
            </div>
        </fieldset>

        <fieldset data-part="range">
            <legend class="h6">A run of days in a row</legend>
            <div class="row g-2">
                <div class="col-6">
                    <label class="form-label" for="f-from">First day</label>
                    <input class="form-control" type="date" name="from" id="f-from" value="<?php echo $esc($val('from')); ?>">
                </div>
                <div class="col-6">
                    <label class="form-label" for="f-to">Last day</label>
                    <input class="form-control" type="date" name="to" id="f-to" value="<?php echo $esc($val('to')); ?>">
                </div>
            </div>
            <div class="mt-2">
                <div class="form-label mb-1">Leave out these days of the week</div>
                <?php foreach ($days as $k => $name): ?>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="checkbox" name="excludeWeekdays[]" id="xd-<?php echo $k; ?>" value="<?php echo $k; ?>"<?php echo in_array((string) $k, $list('excludeWeekdays'), true) ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="xd-<?php echo $k; ?>"><?php echo $esc($name); ?></label>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="mt-2">
                <label class="form-label" for="f-xdates">Leave out these dates (one per line, like 2027-03-14)</label>
                <textarea class="form-control" name="excludeDates" id="f-xdates" rows="3"><?php echo $esc($text('excludeDates')); ?></textarea>
            </div>
        </fieldset>

        <fieldset>
            <legend class="h6">Time of day (the same on every date)</legend>
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" name="allDay" id="f-allday" value="1"<?php echo $val('allDay') === '1' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="f-allday">All day (no start or end time)</label>
            </div>
            <div class="row g-2">
                <div class="col-6">
                    <label class="form-label" for="f-time">Starts</label>
                    <input class="form-control" type="time" name="time" id="f-time" value="<?php echo $esc($val('time')); ?>">
                </div>
                <div class="col-6">
                    <label class="form-label" for="f-etime">Ends (optional)</label>
                    <input class="form-control" type="time" name="endTime" id="f-etime" value="<?php echo $esc($val('endTime')); ?>">
                </div>
            </div>
        </fieldset>

        <div class="d-flex flex-wrap gap-2">
            <button type="submit" name="action" value="preview" class="btn btn-outline-secondary">Show me the dates</button>
            <button type="submit" name="action" value="save" class="btn btn-primary">Save the schedule</button>
            <a class="btn btn-link" href="<?php echo $esc(Site::url('noticeboard') . $boardQuery); ?>">Back to the board</a>
        </div>
    </form>
</div>
<script nonce="<?php echo $esc($nonce); ?>">
(function () {
    // Show only the part of the form for the chosen kind. Without this script every part is shown.
    var form = document.querySelector('[data-schedule-form]');
    if (!form) { return; }
    function apply() {
        var chosen = form.querySelector('input[name="when"]:checked');
        var kind = chosen ? chosen.value : 'once';
        form.querySelectorAll('[data-part]').forEach(function (part) {
            part.hidden = part.getAttribute('data-part') !== kind;
        });
    }
    form.addEventListener('change', apply);
    apply();
})();
</script>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
