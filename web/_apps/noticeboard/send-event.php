<?php
// Path: _apps/noticeboard/send-event.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — send an event to a noticeboard 📅 (#1257, package PE, D-278)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/send-event?event=<n>. Shows the boards this person may
 * put the event on (by the organisation's rule, `NoticeboardEvents`) and sends
 * it. Every refusal is the same plain words as the rule itself; who may press
 * the button is asked again inside the transaction that writes, under the
 * board's row lock. Sending never changes the event.
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\NoticeboardEvents;
use Portal\Core\NoticeboardManage;
use Portal\Core\Site;

$ctx    = NoticeboardManage::start($mysqli);
$siteId = $ctx['siteId'];
$userId = $ctx['userId'];
$source  = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$eventId = NoticeboardManage::number($source['event'] ?? null);
$event   = $eventId > 0 ? NoticeboardEvents::readEvent($mysqli, $siteId, $eventId) : null;
// The same answer for "no such event", "not this organisation's" and "you cannot see it".
if ($event === null || (int) $event['isDeleted'] === 1 || NoticeboardEvents::mayViewEvent($mysqli, $userId, $siteId, $eventId) === false) {
    NoticeboardManage::notFound('Event');
}
$esc  = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$back = Site::url('calendar/event') . '?slug=' . rawurlencode((string) $event['eventSlug']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('The form had expired. Nothing was changed. Please try again.', 'danger');
        header('Location: ' . $back);
        exit();
    }
    $boardId = NoticeboardManage::number($_POST['board'] ?? null);
    if ($boardId <= 0) {
        NoticeboardManage::flash('Choose a noticeboard.', 'danger');
        header('Location: ' . Site::url('noticeboard/send-event') . '?event=' . $eventId);
        exit();
    }
    $result = NoticeboardEvents::send($mysqli, $userId, $siteId, $boardId, $eventId);
    NoticeboardManage::flash($result['message'], $result['ok'] === true ? 'success' : 'danger');
    header('Location: ' . $back);
    exit();
}

$boards = NoticeboardEvents::boardsToChooseFrom($mysqli, $userId, $siteId, $event);
$rule   = NoticeboardEvents::effectiveRule($mysqli, $siteId);

$pageTitle   = 'Send to noticeboard';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Calendar' => Site::url('calendar'), (string) $event['eventName'] => $back, 'Send to noticeboard' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 42rem;">
    <h1 class="h3 mb-3"><i class="fa-solid fa-thumbtack me-2"></i>Send "<?php echo $esc($event['eventName']); ?>" to a noticeboard</h1>
    <?php echo NoticeboardManage::takeFlash(); ?>
    <p>The notice follows the event: if you change the event, the notice changes with it; a cancelled event shows as cancelled; and the notice ends when the event ends. Its title, date, time and place can only be changed on the event. Removing the notice from the board never deletes the event.</p>
    <?php if ($boards === []): ?>
        <div class="alert alert-info" role="status">
            There is no noticeboard you may put this event on. This organisation lets <?php echo $esc(NoticeboardEvents::ruleWords($rule)); ?> do that, the event must be published, and the event must have a picture or the organisation must allow a plain card.
        </div>
    <?php else: ?>
        <form method="post" action="<?php echo $esc(Site::url('noticeboard/send-event')); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
            <input type="hidden" name="event" value="<?php echo (int) $eventId; ?>">
            <fieldset class="mb-3">
                <legend class="h6">Which noticeboard?</legend>
                <?php foreach ($boards as $i => $b): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="board" id="board<?php echo (int) $b['boardID']; ?>" value="<?php echo (int) $b['boardID']; ?>"<?php echo $i === 0 ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="board<?php echo (int) $b['boardID']; ?>"><?php echo $esc($b['name']); ?></label>
                    </div>
                <?php endforeach; ?>
            </fieldset>
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary">Send to noticeboard</button>
                <a class="btn btn-outline-secondary" href="<?php echo $esc($back); ?>">Cancel</a>
            </div>
        </form>
    <?php endif; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
