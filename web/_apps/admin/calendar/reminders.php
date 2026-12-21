<?php
// Path: _apps/admin/calendar/reminders.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Event reminder cron status (#329)
 * -----------------------------------------------------------------------------
 * Shows the configured cron token + last-run timestamps + the URL to hit.
 *
 * @link https://github.com/MWBMPartners/webMS-Intra/issues/329
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Settings;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) { http_response_code(403); exit('Forbidden'); }

$enabled = (string) Settings::get('reminders.enabled', '1');
$token   = (string) Settings::get('reminders.cron_token', '');

// 📋 Recent runs (any reminderType).
$recent = [];
$result = $mysqli->query('SELECT eventID, reminderType, recipientCount, sentAt FROM tblEventReminderLog ORDER BY sentAt DESC LIMIT 30');
while ($r = $result->fetch_assoc()) { $recent[] = $r; }

// 📅 Upcoming events with pending reminders.
//
// 👁️ EventVisibility (#514 D5, fix round 1: checker finding 2b). This "upcoming" list is for
// administrators to see what the cron job is about to send reminders for, so it deliberately
// leaves imported events OUT — this list is not where a viewer's own reminder is decided; the
// reminder job itself (cron/event-reminders.php) still sends reminders for imported events under
// P2's rule, this page just does not preview them here. Before this fix, an old-flag administrator
// (or anybody the "no siteID condition" pre-existing gap lets in — see the follow-up issue this
// fix round raises) could read a HIDDEN imported event's name here even though the event page
// itself gives that same viewer a 404. This cannot fix the missing siteID scoping (a separate,
// pre-existing cross-organisation gap, not #514's to fix inside P3).
//
// 🕰️ "The next 48 hours" on EACH EVENT'S OWN CLOCK (#804). This was
//    `BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 48 HOUR)` -- the DATABASE
//    SERVER's clock in its own session zone -- so the preview showed events
//    that had already begun, or left out ones about to, whenever an event's
//    zone was far from the database host's. Exact inside SQL, so `LIMIT 20` is
//    filled from the right rows. This list is not scoped to one organisation
//    (see above), so every organisation's zones are read (siteId null).
$nowOnClock = \Portal\Core\Events::nowOnItsOwnClock($mysqli, 'e', null);
// ⏱️ SOONEST BY THE REAL MOMENT (#811): ordered by
//    `Events::soonestByRealStart()`, not by readings from different clocks
//    (an Auckland 20:00 happens before a New York 10:00 on the same date).
//    The statement is unchanged apart from the optional upper bound and limit
//    that helper asks for.
$readUpcoming = static function (?string $upTo, ?int $max) use ($mysqli, $nowOnClock): array {
    $stmt = $mysqli->prepare(
        'SELECT e.eventID, e.eventName, e.startDateTime, e.timezone, '
        . '  (SELECT COUNT(*) FROM tblEventReminderLog WHERE eventID = e.eventID) AS sentCount '
        . 'FROM tblEvents e '
        . 'WHERE e.isDeleted = 0 AND e.status = "published" AND e.externalFeedID IS NULL '
        . '  AND `e`.`startDateTime` >= ? '
        . '  AND `e`.`startDateTime` BETWEEN ' . $nowOnClock['sql'] . ' AND DATE_ADD(' . $nowOnClock['sql'] . ', INTERVAL 48 HOUR) '
        . ($upTo === null ? '' : '  AND `e`.`startDateTime` <= CAST(? AS DATETIME) ')
        . 'ORDER BY e.startDateTime ASC, e.eventID ASC' . ($max === null ? '' : ' LIMIT ?')
    );
    if ($stmt === false) {
        return [];
    }
    $stmt->bind_param(
        's' . $nowOnClock['types'] . $nowOnClock['types'] . ($upTo === null ? '' : 's') . ($max === null ? '' : 'i'),
        ...array_merge([\Portal\Core\Events::looseUtcBound('-1 day')], $nowOnClock['params'], $nowOnClock['params'],
            $upTo === null ? [] : [$upTo], $max === null ? [] : [$max])
    );
    $stmt->execute();
    $got = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $got;
};
$upcoming = \Portal\Core\Events::soonestByRealStart($mysqli, null, 20, $readUpcoming);

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
$cronUrl = $scheme . '://' . $host . '/cron/event-reminders?key=<YOUR_TOKEN>';

$pageTitle = 'Event reminder cron';
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width:880px;">
    <h1 class="h4 mb-3"><i class="fa-solid fa-bell me-2 text-primary"></i>Event reminder cron</h1>

    <div class="card mb-4">
        <div class="card-header">Configuration</div>
        <div class="card-body small">
            <p class="mb-1">Status: <span class="badge <?php echo $enabled === '1' ? 'bg-success' : 'bg-secondary'; ?>"><?php echo $enabled === '1' ? 'Enabled' : 'Disabled'; ?></span> (toggle via <?php echo \Portal\Core\SettingLabels::mention('reminders.enabled'); ?> in <a href="<?php echo htmlspecialchars(Site::url('admin/settings'), ENT_QUOTES, 'UTF-8'); ?>">/admin/settings</a>)</p>
            <p class="mb-1">Cron URL: <code><?php echo htmlspecialchars($cronUrl, ENT_QUOTES, 'UTF-8'); ?></code></p>
            <p class="mb-0">Token: <?php echo $token === '' ? '<span class="text-danger">NOT SET — generate one in <a href="' . htmlspecialchars(Site::url('admin/settings'), ENT_QUOTES, 'UTF-8') . '">/admin/settings</a> under &ldquo;Scheduled job key: event reminders&rdquo; <code class="small">reminders.cron_token</code></span>' : '<span class="text-success">configured (' . strlen($token) . ' chars)</span>'; ?></p>
            <hr>
            <p class="text-muted mb-0">Schedule recommendation: every 15 minutes. DreamHost cron tab → <code>0,15,30,45 * * * * curl -s "<?php echo htmlspecialchars($cronUrl, ENT_QUOTES, 'UTF-8'); ?>" &gt; /dev/null</code></p>
        </div>
    </div>

    <h2 class="h6">Upcoming events (next 48h)</h2>
    <?php if (count($upcoming) === 0): ?>
        <p class="text-muted small">No events in the next 48 hours.</p>
    <?php else: ?>
        <div class="portal-data-list mb-4">
        <?php foreach ($upcoming as $u): ?>
            <div class="portal-data-row">
                <div class="portal-data-row-main">
                    <strong><?php echo htmlspecialchars((string) $u['eventName'], ENT_QUOTES, 'UTF-8'); ?></strong>
                    <div class="text-muted small"><?php /* #777: a wall-clock reading, put into words without making it a moment */ echo htmlspecialchars(\Portal\Core\I18n::formatClockDateTime((string) $u['startDateTime'], 'l j M, H:i'), ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
                <div class="portal-data-row-aside">
                    <span class="badge bg-info text-dark"><?php echo (int) $u['sentCount']; ?>/3 reminders sent</span>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <h2 class="h6">Recent sends</h2>
    <?php if (count($recent) === 0): ?>
        <p class="text-muted small">No reminder log entries yet.</p>
    <?php else: ?>
        <div class="portal-data-list">
        <?php foreach ($recent as $r): ?>
            <div class="portal-data-row">
                <div class="portal-data-row-main small">
                    Event #<?php echo (int) $r['eventID']; ?>
                    <span class="badge bg-secondary ms-1"><?php echo htmlspecialchars((string) $r['reminderType'], ENT_QUOTES, 'UTF-8'); ?></span>
                    &middot; <?php echo (int) $r['recipientCount']; ?> recipient<?php echo (int) $r['recipientCount'] === 1 ? '' : 's'; ?>
                </div>
                <div class="portal-data-row-aside small text-muted"><?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) $r['sentAt'], 'Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
