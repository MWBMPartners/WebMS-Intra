<?php
// Path: _apps/calendar/_registration_closed.php
/**
 * The page somebody sees when an event they may see is not taking
 * registrations: switched off, not open yet, or closed. It used to be one
 * bare line of text with no heading and no way back.
 *
 * Included by event-register.php and event-register-save.php, ONLY after the
 * visibility rule has found the event for this viewer (a refused or missing
 * event gets Router::renderEventUnavailable() instead). Expects $event (with
 * eventName), $slug and $registrationRefusal (a key of the list below).
 * The one exception is 'members-only' from the save handler, which answers
 * before it has read which event was posted: it has no $event and no $slug.
 */

declare(strict_types=1);

use Portal\Core\I18n;
use Portal\Core\Site;

[$refusalStatus, $refusalWords] = match ($registrationRefusal) {
    'not-yet' => [403, 'Registration for this event opens on '
        . I18n::formatClockDateTime((string) ($event['registrationOpensAt'] ?? ''), 'l j F Y, H:i') . '.'],
    'closed'  => [403, 'Registration for this event has closed.'],
    'members-only' => [403, 'Online registration is open to signed-in members only at the moment. '
        . 'If you have an account, please sign in first. Otherwise, please contact the organisers.'],
    default   => [404, 'This event is not taking registrations.'],
};
http_response_code($refusalStatus);

$pageTitle = 'Register';
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4" style="max-width:720px;">
    <h1 class="h3 mb-3"><?php echo htmlspecialchars((string) ($event['eventName'] ?? 'Event registration'), ENT_QUOTES, 'UTF-8'); ?></h1>
    <div class="alert alert-info" role="status" data-registration-refusal="<?php echo htmlspecialchars($registrationRefusal, ENT_QUOTES, 'UTF-8'); ?>">
        <?php echo htmlspecialchars($refusalWords, ENT_QUOTES, 'UTF-8'); ?>
    </div>
    <?php if (isset($slug) === true): ?>
    <a class="btn btn-outline-primary" href="<?php echo htmlspecialchars(Site::url('calendar/event') . '?slug=' . urlencode($slug), ENT_QUOTES, 'UTF-8'); ?>">Back to the event</a>
    <?php else: ?>
    <a class="btn btn-outline-primary" href="<?php echo htmlspecialchars(Site::url('calendar'), ENT_QUOTES, 'UTF-8'); ?>">Back to the calendar</a>
    <?php endif; ?>
</div>
<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
