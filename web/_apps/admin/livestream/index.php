<?php
// Path: public_html/admin/livestream/index.php
/**
 * Admin — Livestream channels + schedules.
 *
 * Single-page CRUD: list channels, add channel inline, list schedules per
 * channel, add schedule inline, toggle/remove via POST actions.
 *
 * @package   Portal\Admin
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/273
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\HostConsole;
use Portal\Core\Livestream;
use Portal\Core\Logger;
use Portal\Core\RateLimiter;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\WebPush;

Auth::ensureSession();
Auth::requireLogin();

// 🚪 WHO GETS IN. This page is for administrators, with ONE exception added on 13 October 2026 (the owner: "coordinators
// of that event too"): an event's coordinator may send the "We're live" push for THAT event. So a person who is not an
// administrator gets past here ONLY for a POST whose action is `notify_live`; opening the page, and every other action
// (adding and deleting channels, adding, switching and deleting schedule slots), stay for administrators. Whether this
// particular person may send for this particular event is decided inside the `notify_live` action below, where the
// event number is read; a person refused there gets the same 403 page as here.
//
// ⚠️ A POSTED VALUE THAT IS A LIST (#612, after the independent check). `action=notify_live` is read here as TEXT only:
// `action[]=x` used to be turned into text with `(string)`, which raises a PHP warning ("Array to string conversion")
// and is reachable by ANY signed-in person since this page started letting non-administrators past this line. A list
// where text belongs now counts as an empty action: an unknown action, refused the ordinary way (403 here for a person
// who is not an administrator, and for an administrator the same quiet return to the dashboard as any unknown action).
// The same is done for the form token and the come-back address below.
$postedAction = is_string($_POST['action'] ?? null) === true ? (string) $_POST['action'] : '';
$isAdmin      = App::isAdmin() === true;
$isGoLivePost = $_SERVER['REQUEST_METHOD'] === 'POST' && $postedAction === 'notify_live';
if ($isAdmin === false && $isGoLivePost === false) {
    Router::renderError(403);
    return;
}

$db     = App::db();
$siteId = Site::id();

// 🔁 Where the person came from, if it was the Host Console's page for an event; '' otherwise. The ONE place
// that decides it, used by the "form token already used" page and by the redirect after a press, so the two
// cannot disagree. The pattern is exactly what the redirect always used: the organisation's part of the address
// (Site::url) then the page, `?id=` and digits, anchored at both ends. It is an allow-list, so it can never be
// an open redirect: anything that is not that one page comes back as ''.
$cameFrom = static function (): string {
    $returnTo = is_string($_POST['returnTo'] ?? null) === true ? (string) $_POST['returnTo'] : '';
    if ($returnTo !== '' && preg_match('#^' . preg_quote(Site::url('admin/host-console/event'), '#') . '\?id=\d+$#', $returnTo) === 1) {
        return $returnTo;
    }
    return '';
};

// 📝 POST handling — single endpoint, action-dispatched.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A form token sent as a LIST (`csrf_token[]=x`) made Auth::verifyCsrf() fail with a type error, which answered "Server
    // Error" (500). It is now an empty token, refused the ordinary way, with the "out of date" page below (#612).
    $postedToken = is_string($_POST['csrf_token'] ?? null) === true ? (string) $_POST['csrf_token'] : '';
    if (Auth::verifyCsrf($postedToken) === false) {
        // ⚠️ WHAT WAS WRONG HERE (#612): this answered a bare "Bad request" and nothing else. A double-click
        // on "Send We're live" sends the form twice with the same form token; the first press uses the token
        // up, the second is refused HERE, and the administrator was left on that bare page with no sign that
        // the first press had worked. The status is still 400 and nothing is changed or sent (this is the
        // form-token check and it is not loosened); only the words and a way back are new. The buttons now
        // also switch themselves off when pressed (see the script at the bottom), so a double-click should
        // no longer reach this. WHAT THIS CANNOT DO: tell the person whether the first press worked.
        http_response_code(400);
        $backTo = $cameFrom();
        $backTo = $backTo !== '' ? trim($backTo) : Site::url('admin/livestream/channels');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>This page was out of date</title></head><body>'
            . '<p>This page was out of date, so nothing was changed. If you pressed a button twice, only the first press counted.</p>'
            . '<p><a href="' . htmlspecialchars($backTo, ENT_QUOTES, 'UTF-8') . '">Go back and look at the result</a></p>'
            . '</body></html>';
        exit();
    }
    $action = $postedAction;

    if ($action === 'add_channel') {
        $name      = trim((string) ($_POST['name'] ?? ''));
        $platform  = (string) ($_POST['platform'] ?? 'youtube');
        $vid       = trim((string) ($_POST['channelOrVideoId'] ?? ''));
        $override  = trim((string) ($_POST['embedHtmlOverride'] ?? ''));
        $allowed   = ['youtube','youtube-live','vimeo','twitch','facebook','custom'];
        if (in_array($platform, $allowed, true) === false) {
            $platform = 'youtube';
        }
        if ($name !== '') {
            $stmt = $db->prepare(
                'INSERT INTO tblLivestreamChannel (siteID, name, platform, channelOrVideoId, embedHtmlOverride) '
                . 'VALUES (?, ?, ?, ?, ?)'
            );
            if ($stmt !== false) {
                $vidOrNull      = $vid !== '' ? $vid : null;
                $overrideOrNull = $override !== '' ? $override : null;
                $stmt->bind_param('issss', $siteId, $name, $platform, $vidOrNull, $overrideOrNull);
                $stmt->execute();
                $stmt->close();
            }
        }
    } elseif ($action === 'delete_channel') {
        $channelId = (int) ($_POST['channelID'] ?? 0);
        if ($channelId > 0) {
            $stmt = $db->prepare('DELETE FROM tblLivestreamChannel WHERE channelID = ? AND siteID = ?');
            if ($stmt !== false) {
                $stmt->bind_param('ii', $channelId, $siteId);
                $stmt->execute();
                $stmt->close();
            }
        }
    } elseif ($action === 'add_schedule') {
        $channelId = (int) ($_POST['channelID'] ?? 0);
        $dow       = (int) ($_POST['dayOfWeek'] ?? -1);
        $start     = (string) ($_POST['startTime'] ?? '');
        $end       = (string) ($_POST['endTime'] ?? '');
        // 🕰️ THE SLOT'S CLOCK (#782). Left empty, it is the ORGANISATION's own zone
        //    (Site::timezone(), the one answer to that question, #604); anything else must be a
        //    zone name PHP's main list knows (Site::isZoneName(), the same test the event form
        //    and the organisation form use), or the slot is refused and nothing is stored.
        //    WHAT WAS WRONG: an empty box became "Europe/London", the form arrived with
        //    "Europe/London" already typed in, and ANY text was accepted — so a church in Sydney
        //    that pressed Add without noticing the box had its Saturday 10:00 worked out on
        //    London's clock, and a typo was stored and later read as UTC. A refusal is said out
        //    loud rather than quietly replaced, because a zone nobody chose is how a stream comes
        //    to be announced ten hours early. A posted LIST is not text and counts as empty.
        $tz = is_string($_POST['timezone'] ?? null) === true ? trim((string) $_POST['timezone']) : '';
        if ($tz === '') {
            $tz = Site::timezone();
        }
        if (Site::isZoneName($tz) === false) {
            $_SESSION['flash_msg']  = 'That time zone is not one this portal knows, so the slot was not added. '
                . 'Choose one from the list, or leave the box empty to use this organisation\'s own time zone.';
            $_SESSION['flash_type'] = 'danger';
        } elseif ($channelId > 0 && $dow >= 0 && $dow <= 6 && $start !== '' && $end !== '') {
            // Verify channel belongs to current site before touching schedules.
            $check = $db->prepare('SELECT 1 FROM tblLivestreamChannel WHERE channelID = ? AND siteID = ?');
            $ok = false;
            if ($check !== false) {
                $check->bind_param('ii', $channelId, $siteId);
                $check->execute();
                $ok = $check->get_result()->fetch_row() !== null;
                $check->close();
            }
            if ($ok === true) {
                $stmt = $db->prepare(
                    'INSERT INTO tblLivestreamSchedule (channelID, dayOfWeek, startTime, endTime, timezone) '
                    . 'VALUES (?, ?, ?, ?, ?)'
                );
                if ($stmt !== false) {
                    $stmt->bind_param('iisss', $channelId, $dow, $start, $end, $tz);
                    $stmt->execute();
                    $stmt->close();
                }
            }
        }
    } elseif ($action === 'delete_schedule') {
        $scheduleId = (int) ($_POST['scheduleID'] ?? 0);
        if ($scheduleId > 0) {
            $stmt = $db->prepare(
                'DELETE s FROM tblLivestreamSchedule s '
                . 'INNER JOIN tblLivestreamChannel c ON c.channelID = s.channelID '
                . 'WHERE s.scheduleID = ? AND c.siteID = ?'
            );
            if ($stmt !== false) {
                $stmt->bind_param('ii', $scheduleId, $siteId);
                $stmt->execute();
                $stmt->close();
            }
        }
    } elseif ($action === 'toggle_schedule') {
        $scheduleId = (int) ($_POST['scheduleID'] ?? 0);
        if ($scheduleId > 0) {
            $stmt = $db->prepare(
                'UPDATE tblLivestreamSchedule s '
                . 'INNER JOIN tblLivestreamChannel c ON c.channelID = s.channelID '
                . 'SET s.isActive = 1 - s.isActive '
                . 'WHERE s.scheduleID = ? AND c.siteID = ?'
            );
            if ($stmt !== false) {
                $stmt->bind_param('ii', $scheduleId, $siteId);
                $stmt->execute();
                $stmt->close();
            }
        }
    } elseif ($action === 'notify_live') {
        // 📣 "We're live now" manual push (#322) — the PRIMARY, deterministic
        // go-live trigger. Also postable from the Host Console (which passes
        // an eventID so the push URL binds the live/chat widget to that event).

        // 👤 WHO MAY SEND IT (owner, 13 October 2026: "coordinators of that event too"). The EVENT that is posted decides.
        //    - An event number is given: the event must exist and belong to THIS organisation
        //      (HostConsole::eventBelongsToSite(), the Host Console's own check), AND the person must pass the
        //      Host Console's own test for that event, Auth::isCoordinatorOf($eventId): the SAME two calls event.php
        //      makes, not a second copy of them. That call is true for an administrator too, and for a coordinator
        //      whose place has not been withdrawn. Without the first call a coordinator of an event of ANOTHER
        //      organisation would pass the second.
        //    - NO event number is given (the button on this page itself posts none): only an administrator may send.
        //    A made-up number, another organisation's event and a negative number are refused; to a person who is not
        //    an administrator they all look the same (the 403 page), so the answer says nothing about which numbers
        //    are real; an administrator is told in words, and nothing is sent. A WORD where a number belongs
        //    (`eventID=abc`) is not refused as such: PHP reads it as 0, which is "no number", so it is treated exactly
        //    like a missing one: a 403 for a person who is not an administrator, and for an ADMINISTRATOR the push IS
        //    sent (this page's own button posts no number either), with a link that names no event. A number followed by
        //    letters (`930401abc`) is read as the number in front of them.
        //    The limit of three presses in fifteen minutes stays per ORGANISATION, whoever presses, below.
        $eventId  = (int) ($_POST['eventID'] ?? 0);
        $mayPress = $eventId !== 0
            ? (HostConsole::eventBelongsToSite($eventId, $siteId) === true && Auth::isCoordinatorOf($eventId) === true)
            : $isAdmin;
        if ($mayPress === false && $isAdmin === false) {
            Router::renderError(403);
            return;
        }

        if ($mayPress === false) {
            $_SESSION['flash_msg']  = 'That event was not found in this organisation, so nothing was sent.';
            $_SESSION['flash_type'] = 'warning';
        } elseif (WebPush::isConfigured() === false) {
            $_SESSION['flash_msg']  = 'Web Push is not configured yet — set it up at /admin/integrations/push first.';
            $_SESSION['flash_type'] = 'danger';
        } else {
            $liveNow = Livestream::currentlyLive($siteId);
            if ($liveNow === null) {
                $_SESSION['flash_msg']  = 'No channel is currently scheduled live — nothing to notify.';
                $_SESSION['flash_type'] = 'warning';
            } else {
                // 🚦 THE LIMIT: three presses in fifteen minutes for this organisation. ⚠️ WHAT WAS WRONG HERE
                // (#612): the limit was CHECKED before the push was sent and COUNTED after it, so several
                // administrators pressing at the same moment all passed the check and all sent (six presses at
                // once sent six pushes, with the limit at three). Now the press is counted FIRST, before
                // anything is sent, and the checking and counting happen together while holding this
                // organisation's own row (SELECT … FOR UPDATE inside a short transaction, the way Events and
                // the calendar importer take a turn): the second press waits for the first to finish counting
                // and then sees it. A press that is refused here sends nothing. A press that is counted and
                // then fails to send still stays counted, which is the careful way round.
                $turn = 0;   // 1 = this press may send, 0 = over the limit, -1 = could not be counted
                $db->begin_transaction();
                try {
                    $lock = $db->prepare('SELECT siteID FROM tblSites WHERE siteID = ? FOR UPDATE');
                    if ($lock === false) {
                        throw new \RuntimeException('Could not prepare the lock');
                    }
                    $lock->bind_param('i', $siteId);
                    $lock->execute();
                    $lock->get_result();
                    $lock->close();
                    if (RateLimiter::tooMany('pushgolive:' . $siteId, 3, 900) === true) {
                        $db->rollback();
                        $turn = 0;
                    } else {
                        // 🧹 The family prefix (#712), so an organisation that
                        //    went live once does not leave a row for ever.
                        RateLimiter::recordHit('pushgolive:' . $siteId, 900, 'pushgolive:');
                        $db->commit();
                        $turn = 1;
                    }
                } catch (\Throwable $e) {
                    $db->rollback();
                    $turn = -1;
                }

                if ($turn === 0) {
                    $_SESSION['flash_msg']  = 'Too many "we\'re live" pushes sent recently for this site — try again shortly.';
                    $_SESSION['flash_type'] = 'warning';
                } elseif ($turn === -1) {
                    $_SESSION['flash_msg']  = 'The press could not be counted, so nothing was sent. Please try again.';
                    $_SESSION['flash_type'] = 'danger';
                } else {
                    // 📝 WHO PRESSED IT (#612). Nothing recorded who sent this notice, and now that an event's
                    //    coordinator may send it too, something has to. One activity line: the person (in the log's
                    //    own account column and, as a number, in the words) and the event. NOTHING of the push goes
                    //    into it: no title, no text, no link, no device, no count of devices. Written before the
                    //    send, so a send that crashes is still on record.
                    $pressedBy = (int) ($_SESSION['user_id'] ?? 0);
                    Logger::activity('GoLivePushPressed', 'userID=' . $pressedBy . ', eventID=' . ($eventId > 0 ? (string) $eventId : 'none'), $pressedBy);
                    $liveUrl  = $eventId > 0 ? Site::url('live') . '?eventID=' . $eventId : Site::url('live');
                    $ttl      = (int) (App::settings('push.ttl.golive') ?? '900');
                    // ⚠️ WHAT WAS WRONG HERE (#612): this read the INSTALLATION's name (the `site.name` setting), so
                    // with several organisations every organisation's phones were told "<the installation's name> is
                    // live now", and on a new installation "Portal is live now". Each organisation has its own name;
                    // the page header uses it this way (templates/header.php): the organisation's own name first,
                    // then the setting, then a last resort.
                    $siteName = (string) (Site::branding('name') ?? App::settings('site.name') ?? 'Portal');
                    $stats = WebPush::sendToChannel(
                        $siteId,
                        'livestream',
                        [
                            'title' => $siteName . ' is live now',
                            'body'  => (string) $liveNow['name'],
                            'url'   => $liveUrl,
                            'tag'   => 'golive',
                        ],
                        $ttl,
                        'high',
                        'golive' . $siteId,
                        'pushLivestream'
                    );
                    $_SESSION['flash_msg']  = 'Push sent — ' . $stats['sent'] . ' delivered, ' . $stats['failed'] . ' failed, ' . $stats['pruned'] . ' pruned.';
                    $_SESSION['flash_type'] = $stats['sent'] > 0 ? 'success' : 'warning';
                }
            }
        }

        // 🔁 Return to wherever the button was posted from — Host Console's
        // "We're live" button lives on a per-event page and should stay
        // there; the allowlist keeps this from ever being an open redirect.
        // The Host Console page writes this address with the organisation's part in front
        // (Site::url), so the allow-list expects that same part (see $cameFrom above, #536).
        $returnTo = $cameFrom();
        if ($returnTo !== '') {
            header('Location: ' . $returnTo);
            exit();
        }
    }

    header('Location: ' . Site::url('admin/livestream'));
    exit();
}

// 📋 Load channels + schedules for this site.
$channels = [];
$rs = $db->query('SELECT channelID, name, platform, channelOrVideoId, embedHtmlOverride FROM tblLivestreamChannel WHERE siteID = ' . (int) $siteId . ' ORDER BY name');
if ($rs !== false) {
    while ($r = $rs->fetch_assoc()) {
        $r['schedules'] = [];
        $channels[(int) $r['channelID']] = $r;
    }
    $rs->free();
}
if (count($channels) > 0) {
    $ids = implode(',', array_map('intval', array_keys($channels)));
    $rs = $db->query(
        'SELECT scheduleID, channelID, dayOfWeek, startTime, endTime, timezone, isActive '
        . 'FROM tblLivestreamSchedule WHERE channelID IN (' . $ids . ') '
        . 'ORDER BY dayOfWeek, startTime'
    );
    if ($rs !== false) {
        while ($r = $rs->fetch_assoc()) {
            $channels[(int) $r['channelID']]['schedules'][] = $r;
        }
        $rs->free();
    }
}

$dayNames = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
$csrf     = Auth::csrfToken();
// 🕰️ The organisation's own zone (#782): what a new slot's box starts on, and the clock a slot
//    with an unreadable zone is read on. Asked once, from the one place that answers it (#604).
$orgZone  = Site::timezone($siteId);

// 🔔 "We're live now" push (#322) — only offered when Web Push is
// configured AND a channel is currently in its scheduled window.
$pushConfigured = WebPush::isConfigured();
$currentlyLive  = Livestream::currentlyLive($siteId);

$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

$pageTitle   = 'Livestream';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Livestream' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType !== '' ? $flashType : 'info', ENT_QUOTES, 'UTF-8'); ?>">
        <?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?>
    </div>
<?php endif; ?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-tower-broadcast me-2"></i>Livestream</h1>
        <p class="text-secondary mb-0">Channels and weekly schedule for the live embed.</p>
    </div>
    <div class="d-flex gap-2">
        <form method="post" class="d-inline" id="golive-form">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="notify_live">
            <button type="submit" class="btn btn-primary btn-sm"
                    <?php echo ($pushConfigured === false || $currentlyLive === null) ? 'disabled' : ''; ?>
                    title="<?php echo $pushConfigured === false ? 'Configure Web Push at /admin/integrations/push first' : ($currentlyLive === null ? 'No channel is currently in its scheduled live window' : 'Send a push to everyone subscribed to the livestream channel'); ?>">
                <i class="fa-solid fa-bullhorn me-1"></i>Send "We're live" notification
            </button>
        </form>
        <a href="<?php echo htmlspecialchars(Site::url('live'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm" target="_blank"><i class="fa-solid fa-arrow-up-right-from-square me-1"></i>Open live page</a>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Add a channel</strong></div>
    <div class="card-body">
        <form method="post" class="row g-3">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="add_channel">
            <div class="col-md-4">
                <label class="form-label">Name</label>
                <input type="text" class="form-control" name="name" required maxlength="255" placeholder="Sabbath Service">
            </div>
            <div class="col-md-2">
                <label class="form-label">Platform</label>
                <select class="form-select" name="platform">
                    <option value="youtube">YouTube video</option>
                    <option value="youtube-live">YouTube channel-live</option>
                    <option value="vimeo">Vimeo</option>
                    <option value="twitch">Twitch</option>
                    <option value="facebook">Facebook</option>
                    <option value="custom">Custom embed</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Channel / video ID</label>
                <input type="text" class="form-control" name="channelOrVideoId" maxlength="100" placeholder="dQw4w9WgXcQ">
            </div>
            <div class="col-md-3 d-flex align-items-end">
                <button class="btn btn-primary w-100" type="submit"><i class="fa-solid fa-plus me-1"></i>Add channel</button>
            </div>
            <div class="col-12" data-portal-show-when="platform=custom" data-portal-show-when-filled>
                <label class="form-label small text-muted">Custom embed HTML (only when platform = custom)</label>
                <textarea class="form-control font-monospace small" name="embedHtmlOverride" rows="2" placeholder="<iframe …></iframe>"></textarea>
            </div>
        </form>
    </div>
</div>

<?php if (count($channels) === 0): ?>
    <div class="alert alert-info">No channels yet. Add one above to get started.</div>
<?php else: foreach ($channels as $c): ?>
    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <div>
                <strong><?php echo htmlspecialchars((string) $c['name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                <span class="badge bg-secondary ms-2"><?php echo htmlspecialchars((string) $c['platform'], ENT_QUOTES, 'UTF-8'); ?></span>
                <?php if ($c['channelOrVideoId'] !== null && $c['channelOrVideoId'] !== ''): ?>
                    <code class="ms-2 small"><?php echo htmlspecialchars((string) $c['channelOrVideoId'], ENT_QUOTES, 'UTF-8'); ?></code>
                <?php endif; ?>
            </div>
            <form method="post" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="delete_channel">
                <input type="hidden" name="channelID" value="<?php echo (int) $c['channelID']; ?>">
                <button type="submit"
                        class="btn btn-outline-danger btn-sm"
                        data-confirm="Delete this channel and all its schedules?" data-confirm-destructive="true"
                        title="Delete channel" aria-label="Delete channel">
                    <i class="fa-solid fa-trash" aria-hidden="true"></i>
                </button>
            </form>
        </div>
        <div class="card-body">
            <h6 class="text-muted small text-uppercase mb-3">Weekly schedule</h6>
            <?php if (count($c['schedules']) === 0): ?>
                <p class="text-muted small mb-3">No schedules yet — add the first below.</p>
            <?php else: ?>
                <div class="portal-data-list mb-3">
                    <?php foreach ($c['schedules'] as $s): ?>
                        <div class="row py-2 border-bottom align-items-center">
                            <div class="col-md-2"><strong><?php echo htmlspecialchars($dayNames[(int) $s['dayOfWeek']] ?? '?', ENT_QUOTES, 'UTF-8'); ?></strong></div>
                            <div class="col-md-3 small">
                                <?php echo htmlspecialchars(substr((string) $s['startTime'], 0, 5), ENT_QUOTES, 'UTF-8'); ?>
                                –
                                <?php echo htmlspecialchars(substr((string) $s['endTime'], 0, 5), ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                            <div class="col-md-3 small text-muted">
                                <?php echo htmlspecialchars((string) $s['timezone'], ENT_QUOTES, 'UTF-8'); ?>
                                <?php if (Site::phpCanOpenZone((string) $s['timezone']) === false): ?>
                                    <?php // ⚠️ Said, not hidden (#782): such a slot is read on the organisation's
                                          //    clock (Livestream::zoneOf()), which may not be what was meant. ?>
                                    <br><span class="text-warning">Not a time zone this portal knows, so it is read as <?php echo htmlspecialchars($orgZone, ENT_QUOTES, 'UTF-8'); ?>. Delete it and add it again to choose.</span>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-2">
                                <?php if ((int) $s['isActive'] === 1): ?>
                                    <span class="badge bg-success">Active</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">Paused</span>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-2 text-end">
                                <form method="post" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="toggle_schedule">
                                    <input type="hidden" name="scheduleID" value="<?php echo (int) $s['scheduleID']; ?>">
                                    <button type="submit" class="btn btn-outline-secondary btn-sm">Toggle</button>
                                </form>
                                <form method="post" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="delete_schedule">
                                    <input type="hidden" name="scheduleID" value="<?php echo (int) $s['scheduleID']; ?>">
                                    <button type="submit"
                                            class="btn btn-outline-danger btn-sm"
                                            data-confirm="Delete this schedule slot?" data-confirm-destructive="true"
                                            title="Delete schedule" aria-label="Delete schedule">
                                        <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                    </button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <form method="post" class="row g-2 align-items-end">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="add_schedule">
                <input type="hidden" name="channelID" value="<?php echo (int) $c['channelID']; ?>">
                <div class="col-md-2">
                    <label class="form-label small">Day</label>
                    <select class="form-select form-select-sm" name="dayOfWeek">
                        <?php foreach ($dayNames as $i => $dn): ?>
                            <option value="<?php echo $i; ?>"><?php echo htmlspecialchars($dn, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small">Start</label>
                    <input type="time" class="form-control form-control-sm" name="startTime" value="10:00" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label small">End</label>
                    <input type="time" class="form-control form-control-sm" name="endTime" value="12:00" required>
                </div>
                <div class="col-md-4">
                    <?php // 🕰️ Starts on THIS organisation's own zone (#782); it used to start on
                          //    "Europe/London" for every customer. Empty also means the organisation's. ?>
                    <label class="form-label small" for="ls-tz-<?php echo (int) $c['channelID']; ?>">Time zone</label>
                    <input type="text" class="form-control form-control-sm" id="ls-tz-<?php echo (int) $c['channelID']; ?>" name="timezone"
                           list="ls-zone-names" maxlength="50"
                           value="<?php echo htmlspecialchars($orgZone, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="col-md-2">
                    <button class="btn btn-outline-primary btn-sm w-100" type="submit"><i class="fa-solid fa-plus me-1"></i>Add</button>
                </div>
            </form>
        </div>
    </div>
<?php endforeach; endif; ?>

<?php // 🕰️ One list of zone names for every slot form above (#782), the same list Site::isZoneName() tests. ?>
<datalist id="ls-zone-names">
    <?php foreach (Site::zoneNames() as $zoneName): ?>
        <option value="<?php echo htmlspecialchars($zoneName, ENT_QUOTES, 'UTF-8'); ?>">
    <?php endforeach; ?>
</datalist>

<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
// 🛑 Switch the "We're live" button off the moment its form is sent (#612). A double-click sent the form
// twice with the same form token: the first press worked, the second was refused, and the person was left on
// a bare "Bad request" page. A button that is already switched off cannot be pressed a second time. The page
// that comes back after the press has a fresh button. WHAT THIS CANNOT DO: stop a person who reloads the
// page and presses again; that is a second push, and the limit of three in fifteen minutes still applies.
(function () {
    'use strict';
    var form = document.getElementById('golive-form');
    if (form === null) { return; }
    form.addEventListener('submit', function () {
        var button = form.querySelector('button[type="submit"]');
        if (button !== null) { button.disabled = true; }
    });
}());
</script>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
