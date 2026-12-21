<?php
// Path: public_html/prayer-requests/save.php
/**
 * -----------------------------------------------------------------------------
 * Prayer Requests — Save Handler (Logged-in) 🙏
 * -----------------------------------------------------------------------------
 * POST endpoint for logged-in members submitting a new prayer request.
 *   - Verifies CSRF
 *   - Validates subject / body / visibility / anonymous flag
 *   - Honours requireModeration setting (pending vs active)
 *   - Honours allowCongregationFeed setting (downgrades to leadership if off)
 *   - Opt-in round-robin auto-assign to a prayer partner (#311, migration 148)
 *
 * @package   Portal\PrayerRequests
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.4.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\FormKeep;
use Portal\Core\Logger;
use Portal\Core\PrayerChain;
use Portal\Core\Site;
use Portal\Core\RateLimiter;

// 🛡️ Only POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('prayer-requests/submit'), true, 302);
    exit();
}

Auth::ensureSession();
Auth::requireLogin();

// 💾 Keep what was typed when this form is sent back (#1263 M13). The words go
//    in the member's own session for fifteen minutes and are handed back once
//    by submit.php; never a password, token or file (FormKeep::NEVER_KEPT).
$keepForRetry = static function (): void {
    FormKeep::keepNow('prayer', $_POST, Site::id());
};

// 🚦 Feature gate
if ((App::settings('prayer-requests.enabled') ?? 'true') !== 'true') {
    header('Location: ' . Site::url('prayer-requests'), true, 302);
    exit();
}

// 🔐 CSRF
if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    Logger::activity('PrayerRequestRejected', 'Invalid CSRF on prayer-requests/save');
    $keepForRetry();
    header('Location: ' . Site::url('prayer-requests/submit') . '?err=csrf', true, 302);
    exit();
}

// 📥 Input
$subject     = trim((string) ($_POST['subject'] ?? ''));
$body        = trim((string) ($_POST['body'] ?? ''));
$visibility  = (string) ($_POST['visibility'] ?? 'leadership');
$isAnonymous = isset($_POST['isAnonymous']) === true && $_POST['isAnonymous'] === '1' ? 1 : 0;

// 🛡️ Validate
if ($subject === '' || $body === '') {
    $keepForRetry();
    header('Location: ' . Site::url('prayer-requests/submit') . '?err=required', true, 302);
    exit();
}
if (mb_strlen($subject) > 255) {
    $subject = mb_substr($subject, 0, 255);
}
if (mb_strlen($body) > 4000) {
    $body = mb_substr($body, 0, 4000);
}
if ($visibility !== 'leadership' && $visibility !== 'congregation') {
    $visibility = 'leadership';
}

// 🔒 Downgrade visibility if congregation feed is disabled site-wide
if ($visibility === 'congregation'
    && (App::settings('prayer-requests.allowCongregationFeed') ?? 'true') !== 'true'
) {
    $visibility = 'leadership';
}

// 🚦 Decide initial status based on moderation setting
$requireModeration = (App::settings('prayer-requests.requireModeration') ?? 'true') === 'true';
$initialStatus     = $requireModeration === true ? 'pending' : 'active';

// 🌐 Capture context
$siteId = Site::id();
$user   = App::user();
$userId = (int) ($user['userID'] ?? 0);

// 🛑 This used to read the Cloudflare and X-Forwarded-For headers directly and
//    believe them. Anybody can send those headers, so anybody could claim any
//    address they liked. RateLimiter::clientIp() is now the ONE place in the
//    portal that decides which address to believe: it trusts those headers only
//    when the request really arrived through a proxy listed in the
//    portal.trustedProxies setting, and otherwise uses the address the
//    connection actually came from. Delegating means a fix to that rule reaches
//    this code too, instead of this copy quietly drifting out of step - which is
//    exactly how it went wrong. Here the address is written into the prayer
//    request, a record that is only worth keeping if it is true.
$ip = RateLimiter::clientIp();
$ip = mb_substr((string) $ip, 0, 45);

// 💾 Insert
$stmt = $mysqli->prepare(
    'INSERT INTO tblPrayerRequests '
    . '(siteID, submitterID, submitterIP, subject, body, visibility, status, isAnonymous) '
    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
);
if ($stmt === false) {
    Logger::errorPlatform('MySQL', 'Error', 'PR_INSERT_PREP', $mysqli->error, '');
    $keepForRetry();
    header('Location: ' . Site::url('prayer-requests/submit') . '?err=failed', true, 302);
    exit();
}

// 🔤 Types, in the order of the INSERT above: siteID i, submitterID i, IP s,
//    subject s, body s, visibility s, STATUS s, isAnonymous i. The status used to
//    be bound as a whole number ('iissssi' . 'i' — the seventh letter was an i),
//    so 'pending' became 0 and the database, which refuses a value that does not
//    fit, answered "Data truncated for column 'status'": every request a signed-in
//    member sent ended in a bare 500 error (found by tools/member-ux-selftest.php).
$stmt->bind_param(
    'iisssssi',
    $siteId,
    $userId,
    $ip,
    $subject,
    $body,
    $visibility,
    $initialStatus,
    $isAnonymous
);
$ok = $stmt->execute();
$newId = (int) $stmt->insert_id;
$stmt->close();

if ($ok === false) {
    Logger::errorPlatform('MySQL', 'Error', 'PR_INSERT_FAIL', $mysqli->error, '');
    $keepForRetry();
    header('Location: ' . Site::url('prayer-requests/submit') . '?err=failed', true, 302);
    exit();
}

// ✅ Saved: nothing is left kept.
FormKeep::forgetNow('prayer');

Logger::activity('PrayerRequestSubmitted', 'Request #' . $newId . ' submitted (status=' . $initialStatus . ')');

// 🙏 Opt-in round-robin auto-assign (#311, migration 148) — no-op unless
// prayer-requests.autoAssign = 'true'; swallows its own failures.
PrayerChain::maybeAutoAssign($siteId, $newId);

// 🪝 Outbound webhook (#324) — fire-and-forget. Never blocks the user flow.
\Portal\Core\WebhookDispatcher::emit('prayer-requests.created', [
    'requestID'    => $newId,
    'subject'      => $subject,
    'isAnonymous'  => $isAnonymous === 1,
    'status'       => $initialStatus,
    'visibility'   => $visibility,
]);

// 💬 Chat alerts: only a request that is live AND shared with everyone. An
//    anonymous one is announced only through its OWN switch (`prayer.anonymous`,
//    off for every channel until an administrator ticks it, D-257). The notice
//    carries no words and no name either way. Never throws.
if ($initialStatus === 'active' && $visibility === 'congregation') {
    if ($isAnonymous === 1) {
        \Portal\Core\ChatAlerts::notify('prayer.anonymous', [], $siteId);
    } else {
        \Portal\Core\ChatAlerts::notify('prayer.shared', [], $siteId);
    }
}

// 🔀 Redirect — pending shows a "thanks, awaiting review" message; active jumps straight to view
if ($initialStatus === 'pending') {
    header('Location: ' . Site::url('prayer-requests') . '?submitted=1', true, 302);
} else {
    header('Location: ' . Site::url('prayer-requests/view') . '?id=' . $newId, true, 302);
}
exit();
