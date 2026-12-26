<?php
// Path: _apps/admin/calendar/holidays-save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — the buttons on the Public holidays page 🎉✍️ (D-288, D-290)
 * -----------------------------------------------------------------------------
 * POST only. It decides nothing about holidays itself: every choice is judged
 * and stored by `HolidayCalendar`, every date is written by `FeedImporter`.
 *
 *   preview     fetch and read the chosen list and SHOW what it holds. Nothing
 *               is written, no calendar is made. The answer waits in the
 *               session (counts and a few names only) for the page to print.
 *   switch-on   make the organisation's public-holiday calendar and run its
 *               first check at once.
 *   change      change the place, source or who can see the dates, and check
 *               again at once.
 *   check-now   run a check now.
 *   suggest-nation  ask Ordnance Survey which nation a typed postcode is in and SHOW it (D-291/D-292).
 *               Nothing is chosen or saved; the postcode is never kept, logged or shown again.
 *
 * THE ORDER OF CHECKS (the same as the other Outside calendars handlers):
 * a GET goes back to the page; signed in; an administrator OF THIS
 * ORGANISATION, else the portal's 403; the form token before anything with a
 * side effect; then the action. Every address is built by `Site::url()`.
 *
 * NOTHING A PERSON TYPED IS PUT BACK INTO A MESSAGE, and no address, postcode
 * or key is ever logged: `HolidayCalendar` records only the calendar number,
 * the country and nation codes and the source kind.
 *
 * @package   Portal\App\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\EventVisibility;
use Portal\Core\FeedImporter;
use Portal\Core\HolidayCalendar;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\UkGovServices;

$pageUrl = Site::url('admin/calendar/holidays');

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

if (in_array($action, ['preview', 'switch-on', 'change', 'check-now', 'suggest-nation'], true) === false) {
    $finish('Unknown action. Nothing was changed.', 'danger', $pageUrl);
}

if (HolidayCalendar::columnsExist($mysqli) === false) {
    $finish('Public holidays need the database upgrade first: run it at Admin, Upgrade, then come back.', 'warning', $pageUrl);
}

// 🔄 Check now: the organisation's own holiday calendar, found by organisation.
if ($action === 'check-now') {
    $ids = HolidayCalendar::holidayFeedIds($mysqli, $siteId);
    if ($ids === []) {
        $finish('Public holidays are not switched on yet.', 'danger', $pageUrl);
    }
    $answer = FeedImporter::refresh($mysqli, $ids[0], 'manual', $userId);
    Logger::activity('PublicHolidaysChecked', 'Calendar #' . $ids[0], $userId);
    $finish((string) $answer['message'], $answer['outcome'] === 'failed' ? 'warning' : ($answer['outcome'] === 'skipped' ? 'info' : 'success'), $pageUrl);
}

// 📝 The three that carry a choice. Only the fields the form has, as text.
$fields = ['country', 'confirmPlace', 'kind', 'region', 'url', 'listPath', 'datePath', 'titlePath', 'notesPath',
    'noOfficial', 'audience', 'website', 'regionGeneral'];
$post = [];
foreach ($fields as $field) {
    $post[$field] = is_string($_POST[$field] ?? null) === true ? (string) $_POST[$field] : '';
}

// 🇬🇧 Suggest my nation: ask Ordnance Survey (through the ONE class that applies the switches, the
//    key and the daily limit) which nation a typed postcode is in, and SHOW it. Nothing is chosen or
//    saved. The postcode is read here, handed over and dropped: it is not put in the session (only the
//    nation's word or a sentence is), not in the activity record and not in any message.
if ($action === 'suggest-nation') {
    $_SESSION['holiday_form'] = $post;   // what was typed above stays, so nothing is typed twice
    unset($_SESSION['holiday_preview'], $_SESSION['holiday_nation']);
    if (in_array($post['kind'], ['', 'official'], true) === false) {
        $finish('The nation suggestion is only for the UK government\'s list. Nothing was asked.', 'warning', $pageUrl . '#nation-suggest');
    }
    $typedPostcode = is_string($_POST['nationPostcode'] ?? null) === true ? trim((string) $_POST['nationPostcode']) : '';
    if (strlen($typedPostcode) > 20) {
        $typedPostcode = '';   // far too long for a postcode: refused as not valid, before anything is sent
    }
    if ($typedPostcode === '') {
        $finish('Type a postcode first. Nothing was asked.', 'warning', $pageUrl . '#nation-suggest');
    }
    try {
        $suggestion = UkGovServices::nationSuggestion($mysqli, $siteId, $typedPostcode);
    } catch (\Throwable $e) {
        Logger::errorPlatform('HolidayCalendar', 'Error', 'HOLIDAY_NATION', 'Suggesting a nation failed', 'The look-up threw an error.');
        $finish($failed, 'danger', $pageUrl . '#nation-suggest');
    }
    unset($typedPostcode);
    // Only the fixed words go to the page: never the postcode, never Ordnance Survey's own text.
    $_SESSION['holiday_nation'] = ['ok' => $suggestion['ok'] === true, 'nation' => $suggestion['nation'], 'fromLetters' => ($suggestion['fromLetters'] ?? false) === true, 'sentence' => $suggestion['sentence']];
    Logger::activity('NationSuggestionAsked', 'A nation suggestion was asked for', $userId);
    $finish($suggestion['ok'] === true ? 'Here is a suggestion. Nothing has been chosen or saved.' : 'No suggestion was made. Nothing has been chosen or saved.', $suggestion['ok'] === true ? 'info' : 'warning', $pageUrl . '#nation-suggest');
}

$judged = HolidayCalendar::validate($post);

if ($action === 'preview') {
    // What was typed is kept for the page to fill the form again (never the token).
    // A refused choice keeps it too, so nothing has to be typed twice.
    $_SESSION['holiday_form'] = $post;
    if ($judged['ok'] !== true) {
        unset($_SESSION['holiday_preview']);
        $finish($judged['message'], 'danger', $pageUrl);
    }
    try {
        $result = HolidayCalendar::preview($mysqli, $siteId, $judged['choice']);
    } catch (\Throwable $e) {
        Logger::errorPlatform('HolidayCalendar', 'Error', 'HOLIDAY_PREVIEW', 'Previewing public holidays failed', $e->getMessage());
        $finish($failed, 'danger', $pageUrl);
    }
    $_SESSION['holiday_preview'] = $result;
    $finish(
        $result['ok'] === true
            ? 'Here is what that list holds. Nothing has been saved yet.'
            : $result['message'],
        $result['ok'] === true ? 'info' : 'warning',
        $pageUrl . '#preview'
    );
}

if ($judged['ok'] !== true) {
    $_SESSION['holiday_form'] = $post;
    $finish($judged['message'], 'danger', $pageUrl);
}

try {
    $result = ($action === 'switch-on')
        ? HolidayCalendar::switchOn($mysqli, $siteId, $userId, $judged['choice'])
        : HolidayCalendar::change($mysqli, $siteId, $userId, $judged['choice']);
} catch (\Throwable $e) {
    Logger::errorPlatform('HolidayCalendar', 'Error', 'HOLIDAY_SAVE', 'Saving public holidays failed', $e->getMessage());
    $finish($failed, 'danger', $pageUrl);
}
if ($result['ok'] !== true) {
    $_SESSION['holiday_form'] = $post;
    $finish($result['message'], 'danger', $pageUrl);
}
unset($_SESSION['holiday_form'], $_SESSION['holiday_preview']);

// ▶️ The first (or the changed) check runs now, so the dates appear without waiting a day.
$ids = HolidayCalendar::holidayFeedIds($mysqli, $siteId);
$message = $result['message'];
if ($ids !== []) {
    $answer  = FeedImporter::refresh($mysqli, $ids[0], 'manual', $userId);
    $nowStatus = HolidayCalendar::status($mysqli, $siteId);
    $paused    = ($nowStatus !== null && (int) $nowStatus['isActive'] !== 1);
    $words     = HolidayCalendar::afterSaveWords((string) $result['message'], $answer, $paused);
    $message = $words['message'];
    $type    = $words['type'];
} else {
    $type = 'success';
}
$finish($message, $type, $pageUrl);
