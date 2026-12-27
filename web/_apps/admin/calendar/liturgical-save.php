<?php
// Path: _apps/admin/calendar/liturgical-save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — the buttons on the Catholic liturgical calendar page ✝️✍️ (D-299)
 * -----------------------------------------------------------------------------
 * POST only. `LiturgicalCalendar` judges and stores every choice and
 * `FeedImporter` writes every day; this file only checks who is asking.
 *
 *   preview          fetch (or use the stored answer) and SHOW what it holds.
 *                    No calendar is written; the counts and a few names wait in
 *                    the session.
 *   switch-on        make the organisation's liturgical calendar and run its
 *                    first check at once.
 *   change           change the calendar, language, what is listed or who sees
 *                    it, and check again.
 *   check-now        run a check now.
 *   withhold/release refuse or allow it for every organisation (a global
 *                    administrator only).
 *
 * THE ORDER OF CHECKS, the same as the public holidays handler: a GET goes back
 * to the page; signed in; an administrator OF THIS ORGANISATION; the form token
 * before anything with a side effect; then the action.
 *
 * @package   Portal\App\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\EventVisibility;
use Portal\Core\FeedImporter;
use Portal\Core\HolidayCalendar;
use Portal\Core\LiturgicalCalendar;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

$pageUrl = Site::url('admin/calendar/liturgical');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . $pageUrl, true, 302);
    exit();
}

Auth::ensureSession();
Auth::requireLogin();

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

if (EventVisibility::isAdminOfSite($mysqli, $userId, $siteId) === false) {
    Router::renderError(403);
    return;
}

$finish = static function (string $message, string $type, string $url): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $url, true, 302);
    exit();
};

if (Auth::verifyCsrf(is_string($_POST['csrf_token'] ?? null) === true ? (string) $_POST['csrf_token'] : '') === false) {
    $finish('Invalid or expired form token. Nothing was changed. Please try again.', 'danger', $pageUrl);
}

$action = is_string($_POST['action'] ?? null) === true ? (string) $_POST['action'] : '';
$failed = 'That could not be saved, so nothing was changed. The problem has been recorded.';

if (in_array($action, ['preview', 'switch-on', 'change', 'check-now', 'withhold', 'release'], true) === false) {
    $finish('Unknown action. Nothing was changed.', 'danger', $pageUrl);
}

if (LiturgicalCalendar::columnsExist($mysqli) === false) {
    $finish('The Catholic calendar needs the database upgrade first: run it at Admin, Upgrade, then come back.', 'warning', $pageUrl);
}

// 🛡️ Withholding is for whoever runs the installation, nobody else.
if ($action === 'withhold' || $action === 'release') {
    if (App::isRootAdmin() !== true) {
        Router::renderError(403);
        return;
    }
    $on = ($action === 'withhold');
    if (LiturgicalCalendar::setWithheld($mysqli, $on) !== true) {
        $finish($failed, 'danger', $pageUrl);
    }
    Logger::activity('LiturgicalCalendarWithheld', $on === true ? 'Withheld' : 'Released', $userId);
    $finish(
        $on === true
            ? 'The Catholic calendar is withheld from every organisation. Nobody is asked, and days already listed stay.'
            : 'The Catholic calendar is no longer withheld. Each organisation chooses for itself.',
        'success',
        $pageUrl
    );
}

if ($action === 'check-now') {
    $ids = LiturgicalCalendar::feedIds($mysqli, $siteId);
    if ($ids === []) {
        $finish('The Catholic calendar is not switched on yet.', 'danger', $pageUrl);
    }
    $answer = FeedImporter::refresh($mysqli, $ids[0], 'manual', $userId);
    Logger::activity('LiturgicalCalendarChecked', 'Calendar #' . $ids[0], $userId);
    $finish((string) $answer['message'], $answer['outcome'] === 'failed' ? 'warning' : ($answer['outcome'] === 'skipped' ? 'info' : 'success'), $pageUrl);
}

$post = [];
foreach (['nation', 'locale', 'feasts', 'otherCountry', 'audience', 'website'] as $field) {
    $post[$field] = is_string($_POST[$field] ?? null) === true ? (string) $_POST[$field] : '';
}
$judged = LiturgicalCalendar::validate($siteId, $post);
$_SESSION['litcal_form'] = $post;   // kept so a refused or previewed choice is not typed twice

if ($judged['ok'] !== true) {
    unset($_SESSION['litcal_preview']);
    $finish($judged['message'], 'danger', $pageUrl);
}

if ($action === 'preview') {
    try {
        $result = LiturgicalCalendar::preview($mysqli, $siteId, $judged['choice']);
    } catch (\Throwable $e) {
        Logger::errorPlatform('LiturgicalCalendar', 'Error', 'LITCAL_PREVIEW', 'Previewing the Catholic calendar failed', get_class($e));
        $finish($failed, 'danger', $pageUrl);
    }
    $_SESSION['litcal_preview'] = $result;
    $finish(
        $result['ok'] === true ? 'Here is what that calendar holds. It has not been switched on or changed.' : $result['message'],
        $result['ok'] === true ? 'info' : 'warning',
        $pageUrl . '#preview'
    );
}

try {
    $result = ($action === 'switch-on')
        ? LiturgicalCalendar::switchOn($mysqli, $siteId, $userId, $judged['choice'])
        : LiturgicalCalendar::change($mysqli, $siteId, $userId, $judged['choice']);
} catch (\Throwable $e) {
    Logger::errorPlatform('LiturgicalCalendar', 'Error', 'LITCAL_SAVE', 'Saving the Catholic calendar failed', get_class($e));
    $finish($failed, 'danger', $pageUrl);
}
if ($result['ok'] !== true) {
    $finish($result['message'], 'danger', $pageUrl);
}
unset($_SESSION['litcal_form'], $_SESSION['litcal_preview']);

// ▶️ The first (or the changed) check runs now, so the days appear without waiting a week.
$ids     = LiturgicalCalendar::feedIds($mysqli, $siteId);
$message = (string) $result['message'];
$type    = 'success';
if ($ids !== []) {
    $answer = FeedImporter::refresh($mysqli, $ids[0], 'manual', $userId);
    $now    = LiturgicalCalendar::status($mysqli, $siteId);
    $words  = HolidayCalendar::afterSaveWords($message, $answer, $now !== null && (int) $now['isActive'] !== 1);
    $message = $words['message'];
    $type    = $words['type'];
}
$finish($message, $type, $pageUrl);
