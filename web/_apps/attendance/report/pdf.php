<?php
// Path: _apps/attendance/report/pdf.php
/**
 * -----------------------------------------------------------------------------
 * Attendance: the report as a PDF with charts 📄
 * -----------------------------------------------------------------------------
 * Address: /attendance/report/pdf?format=<ready-made key or own format number>
 *          plus useDates=1 (the chosen dates replace the format's usual dates)
 *          and the report page's own choices (from, to, group, split, who,
 *          compare, compareFrom, compareTo; the old year and month still work).
 *
 * The file is made here, sent straight to the browser and NEVER STORED: no
 * folder, no row, nothing for an erasure, a backup or the part-file sweep to
 * know about (so no `Pdf::create()` and no new folder in `Pdf::PART_FOLDERS`).
 * It changes nothing, so it is a plain GET with no form token.
 *
 * WHO MAY ASK: exactly the people who may open the report page. Everybody else
 * gets the ordinary "page not found", the same as an address that does not
 * exist, so a refused member never learns the download is here (D-106, #529).
 * That is asked FIRST, before the format or any date is looked at.
 *
 * WHAT CAN BE ASKED FOR: a format of THIS organisation only, by its ready-made
 * word or its number, and only while it is switched on. "As on screen" starts
 * switched off, so asking for it then is refused in words, the same answer as
 * a format that does not exist (another organisation's number too). Only that
 * one format also reads `chart` (a kind of chart) and `hide[]` (the keys of
 * series the page's legend had switched off, such as `type:12`).
 *
 * If the PDF tool (dompdf) is not installed or fails, the same report comes
 * back as a page to print, and says why. If only the charts cannot be drawn,
 * the PDF is made without them and says so on its first page.
 *
 * Notes are never in it (see `AttendanceReportPdf`), and what is written to
 * the activity log is numbers and fixed words only.
 *
 * @package   Portal\Attendance
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AttendanceAccess;
use Portal\Core\AttendanceReport;
use Portal\Core\AttendanceReportFormats;
use Portal\Core\AttendanceReportPdf;
use Portal\Core\Auth;
use Portal\Core\I18n;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
if (Auth::check() === false) {
    Auth::requireLogin();
    return;
}

$siteId   = Site::id();
$viewerId = (int) ($_SESSION['user_id'] ?? 0);

// 🔒 First of all: who may see the totals. Everybody else: page not found.
if (AttendanceAccess::mayViewTotals($mysqli, $viewerId, $siteId, App::isAdmin(), App::isRootAdmin()) === false) {
    Router::renderError(404);
    return;
}

$esc       = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$templates = PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR;

/** A plain page that says why there is no PDF, with a way back. */
$say = static function (int $status, string $title, string $message) use ($esc, $templates): void {
    global $pageTitle, $pageSection, $breadcrumbs, $mysqli, $SETTINGS;
    http_response_code($status);
    $pageTitle   = $title;
    $pageSection = 'attendance';
    $breadcrumbs = ['Dashboard' => Site::url(''), 'Attendance' => Site::url('attendance'), 'Reports' => Site::url('attendance/report'), $title => ''];
    header('Cache-Control: private, no-store');
    require $templates . 'header.php';
    echo '<div class="container py-4"><h1 class="h3">' . $esc($title) . '</h1><div class="alert alert-warning" data-report-pdf-refused>'
        . $esc($message) . '</div><p><a href="' . $esc(Site::url('attendance/report')) . '">Back to the attendance report</a></p></div>';
    require $templates . 'footer.php';
};

$zone  = new DateTimeZone(Site::timezone());
$today = AttendanceReport::todayFor($zone);

// 🧾 Which format: a word or a number, as text, never an array.
$key = $_GET['format'] ?? 'monthly-summary';
if (is_string($key) === false || $key === '' || strlen($key) > 40) {
    $say(404, 'Report format', 'That report format is not available. Choose one on the attendance report page.');
    return;
}
$format = AttendanceReportFormats::find($mysqli, $siteId, $key);
if ($format === null) {
    // Not found, not this organisation's, unreadable or switched off: all the same answer.
    $say(404, 'Report format', 'That report format is not available. Choose one on the attendance report page.');
    return;
}

// 📆 "Use the dates chosen on the page" (useDates=1): every format's sections are
// worked out from a start and end day, so the chosen days can replace the format's
// usual dates for ALL of them. Without it a format keeps its own usual dates
// (Monthly summary = last month, Year at a glance = this year); formats set to
// "as asked" already use the chosen days either way.
if (($_GET['useDates'] ?? '') === '1') {
    $format['definition']['dates'] = 'as-asked';
}

// 📅 What was asked. A problem is said in words; nothing is quietly shortened.
$read = AttendanceReport::choices($_GET, $today);
if ($read['problems'] !== [] || $read['refused'] === true) {
    $say(400, 'Report choices', implode(' ', $read['problems']));
    return;
}

$context = [
    'organisation' => trim((string) (Site::current()['siteName'] ?? '')) !== '' ? trim((string) Site::current()['siteName']) : Site::productName(),
    'madeOn'       => I18n::formatClockDateTime(I18n::wallClockNow($zone), 'j F Y, H:i'),
    'today'        => $today,
    'logo'         => ($format['definition']['logo'] ?? false) === true ? AttendanceReportPdf::logoDataUri() : '',
    'onScreen'     => $key === AttendanceReportFormats::AS_ON_SCREEN,
    // ready-made headings that name a month or a year stop being true once the page's dates replace the usual ones
    'datesChosen'  => ($_GET['useDates'] ?? '') === '1' && $format['kind'] !== 'own',
];
if ($context['onScreen'] === true) {
    $chart = $_GET['chart'] ?? '';
    if (is_string($chart) === true && in_array($chart, AttendanceReportPdf::SCREEN_CHARTS, true) === true) {
        $context['chart'] = $chart;
    }
    $hide = [];
    if (is_array($_GET['hide'] ?? null) === true) {
        foreach (array_slice($_GET['hide'], 0, 40) as $name) {
            if (is_string($name) === true && $name !== '' && mb_strlen($name) <= 150) {
                $hide[] = $name;
            }
        }
    }
    $context['hide'] = $hide;
}

$made = AttendanceReportPdf::makeBytes($mysqli, $siteId, $format['definition'], $read['choices'], $context);

if ($made['error'] !== '' && $made['html'] === '') {
    $say(400, 'Report cannot be made', $made['error']);
    return;
}

if ($made['bytes'] !== '') {
    // 📜 Numbers and fixed words only: no name, no date typed by anybody.
    Logger::activity('AttendanceReportPdf', 'Attendance report PDF made: ' . ($format['kind'] === 'own' ? 'own format ' . (int) $format['formatID'] : 'ready-made format ' . $format['key'])
        . ', ' . ($made['charts'] === true ? 'with charts' : 'without charts') . ', ' . strlen($made['bytes']) . ' bytes');
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="attendance-report-' . $made['from'] . '-to-' . $made['to'] . '.pdf"');
    header('Content-Length: ' . strlen($made['bytes']));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $made['bytes'];
    exit;
}

// 🖨️ No PDF tool, or it failed: the same report as a page to print.
$style = preg_match('#<style>(.*?)</style>#s', $made['html'], $m1) === 1 ? $m1[1] : '';
$inner = preg_match('#<body>(.*)</body>#s', $made['html'], $m2) === 1 ? $m2[1] : '';
$pageTitle   = 'Attendance report';
$pageSection = 'attendance';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Attendance' => Site::url('attendance'), 'Reports' => Site::url('attendance/report'), 'Print' => ''];
header('Cache-Control: private, no-store');
require $templates . 'header.php';
?>
<div class="container py-4">
    <div class="alert alert-info" data-report-pdf-fallback>The PDF tool is not working on this server, so here is the report as a page. Use your browser's Print button and choose "Save as PDF".</div>
    <style><?php echo str_replace('</', '<\/', $style); ?>#foot{display:none;}</style>
    <?php echo $inner; ?>
</div>
<?php
require $templates . 'footer.php';
