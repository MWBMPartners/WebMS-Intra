<?php
// Path: _apps/calendar/year-planner.php
/**
 * -----------------------------------------------------------------------------
 * Calendar: print or download the year planner 🖨️
 * -----------------------------------------------------------------------------
 * One address, three answers:
 *
 *   /calendar/year-planner              the form to choose paper and sheets
 *   /calendar/year-planner?format=pdf   the planner as a PDF download
 *   /calendar/year-planner?format=print the planner as a page to print
 *
 * MEMBERS ONLY (owner, 16 December 2026). A printed planner is a whole year of
 * the organisation's diary on one piece of paper, so all three answers are for
 * signed-in members of this organisation. The route is a protected one, so a
 * signed-out request is sent to sign in before this file runs, and the
 * membership question is asked here as well, before anything is read.
 *
 * Where the PDF tool (dompdf) is not installed, or fails, `format=pdf` answers
 * with the print page and says so: every browser can save that as a PDF.
 *
 * @package   Portal\Calendar
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\I18n;
use Portal\Core\Logger;
use Portal\Core\Pdf;
use Portal\Core\Site;
use Portal\Core\TimeLimit;
use Portal\Core\YearPlanner;

Auth::ensureSession();
Auth::requireLogin();

$userId = (int) ($_SESSION['user_id'] ?? 0);
$siteId = Site::id();
$esc    = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

$pageTitle   = 'Print the year planner';
$pageSection = 'calendar';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Calendar' => Site::url('calendar'), 'Print the year planner' => ''];
$templates   = PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR;

// 🔒 Members of this organisation only, decided before anything is read.
if (Site::isOwnOrganisation($userId, $siteId, $mysqli) === false) {
    http_response_code(403);
    require $templates . 'header.php';
    echo '<div class="container py-4"><h1 class="h3">Year planner</h1>'
        . '<div class="alert alert-info" data-year-planner-members-only>The year planner can be printed or '
        . 'downloaded by members of this organisation only.</div></div>';
    require $templates . 'footer.php';
    exit;
}

$zone  = new DateTimeZone(Site::timezone());
$now   = I18n::wallClockNow($zone);
$today = substr($now, 0, 10);

$read     = YearPlanner::options($_GET, (int) substr($today, 0, 4));
$options  = $read['options'];
$problems = $read['problems'];

// The year view's "Print or PDF" button passes the category it is filtered by.
$fromView = $_GET['category'] ?? '';
if ($options['categories'] === [] && is_string($fromView) === true && preg_match('/^[1-9]\d{0,9}$/', $fromView) === 1) {
    $options['categories'] = [(int) $fromView];
}

$format = $_GET['format'] ?? '';
$format = is_string($format) === true && in_array($format, ['pdf', 'print'], true) === true ? $format : '';

$categories = [];
$stmt = $mysqli->prepare(
    'SELECT `categoryID`, `categoryName`, `color`, `displayStyle` FROM `tblEventCategories` '
    . 'WHERE `isActive` = 1 AND `siteID` = ? ORDER BY `sortOrder`, `categoryName`'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $categories[] = $row;
    }
    $stmt->close();
}

$planner = '';
if ($format !== '' && $problems === []) {
    $themes = [];
    $firstYear = (int) $options['year'];
    $lastYear  = $firstYear + 1;
    $stmt = $mysqli->prepare(
        'SELECT `year`, `month`, `themeText` FROM `tblCalendarMonthThemes` '
        . 'WHERE `siteID` = ? AND `year` BETWEEN ? AND ?'
    );
    if ($stmt !== false) {
        $stmt->bind_param('iii', $siteId, $firstYear, $lastYear);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $themes[(int) $row['year'] . '-' . (int) $row['month']] = (string) $row['themeText'];
        }
        $stmt->close();
    }

    $organisation = trim((string) (Site::current()['siteName'] ?? ''));
    $timeFormat   = App::settings('display.timeFormat');
    $plannerEvents = YearPlanner::events($mysqli, $siteId, $userId, $today, $options);
    $planner = YearPlanner::html(
        $options,
        $plannerEvents,
        $categories,
        $themes,
        [
            'organisation' => $organisation !== '' ? $organisation : Site::productName(),
            'printed'      => I18n::formatClockDateTime($now, 'j F Y'),
            'timeFormat'   => is_string($timeFormat) === true && $timeFormat !== '' ? $timeFormat : 'H:i',
            // 📜 The data licences' credit, in its short printed form.
            'credit'       => implode(' ', \Portal\Core\HolidayEventFacts::creditForFeeds(
                $mysqli, $siteId, array_column($plannerEvents, 'externalFeedID'), true
            )),
        ]
    );
}

$fallback = false;
if ($planner !== '' && $format === 'pdf') {
    // A single A1 sheet with a full year takes dompdf a second or two; a
    // shared host's default time limit can be shorter than that.
    TimeLimit::atLeast(60);
    $bytes = false;
    try {
        $bytes = Pdf::renderBytes(
            '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $planner . '</body></html>',
            (string) $options['paper'],
            (string) $options['orientation']
        );
    } catch (Throwable $e) {
        Logger::errorPlatform('dompdf', 'Warning', 'YEAR_PLANNER', 'The year planner PDF could not be made', get_class($e));
    }
    if (is_string($bytes) === true && str_starts_with($bytes, '%PDF-') === true) {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="year-planner-' . (int) $options['year'] . '.pdf"');
        header('Content-Length: ' . strlen($bytes));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $bytes;
        exit;
    }
    $fallback = true;
}

if ($planner !== '') {
    header('Cache-Control: private, no-store');
    // This page draws its own <head> and never loads header.php, where the
    // portal's pages get their security headers, so it sends its own (#1219).
    // It needs very little: its styles are written into it, and its one
    // script (the Print button) carries the nonce.
    header("Content-Security-Policy: default-src 'none'; "
        . "script-src 'nonce-" . App::cspNonce() . "'; "
        . "style-src 'unsafe-inline'; "
        . "img-src 'self' data:; "
        . "base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
    header('X-Content-Type-Options: nosniff');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php
    $pageTitle       = 'Year planner ' . (int) $options['year'];
    $pageDescription = 'The year planner, ready to print.';
    require $templates . 'head-meta.php';
    ?>
    <meta name="robots" content="noindex">
    <style>
        .yp-toolbar { font-family: system-ui, -apple-system, sans-serif; padding: 12px; background: #f1f3f5; border-bottom: 1px solid #ced4da; margin-bottom: 12px; }
        .yp-toolbar p { margin: 0 0 8px; }
        .yp-toolbar button, .yp-toolbar a { font-size: 16px; margin-right: 12px; }
        .yp-toolbar button { padding: 6px 14px; }
        @media screen { .yp-sheet { margin: 0 auto 24px; width: max-content; } }
        @media print { .yp-toolbar { display: none; } }
        .yp-grid td, .yp-grid th, .yp-sheet span { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    </style>
</head>
<body>
    <div class="yp-toolbar">
        <?php if ($fallback === true): ?>
            <p data-year-planner-fallback>The PDF tool is not installed on this server, so here is a page you can print or save as a PDF from your browser.</p>
        <?php endif; ?>
        <p>Choose <?php echo $esc((string) $options['paper'] . ', ' . (string) $options['orientation']); ?> in the print window if it is not already chosen.</p>
        <button type="button" id="yp-print">Print</button>
        <a href="<?php echo $esc(Site::url('calendar/year-planner')); ?>">Change the choices</a>
        <a href="<?php echo $esc(Site::url('calendar') . '?view=year'); ?>">Back to the calendar</a>
    </div>
    <?php echo $planner; ?>
    <script nonce="<?php echo $esc(App::cspNonce()); ?>">
        document.getElementById('yp-print').addEventListener('click', function () { window.print(); });
    </script>
</body>
</html>
    <?php
    exit;
}

if ($problems !== []) {
    http_response_code(400);
}

$monthNames = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
$sheetWords = [
    1 => 'One sheet (the whole year)',
    2 => 'Two sheets (six months each)',
    3 => 'Three sheets (four months each)',
    4 => 'Four sheets (three months each)',
    6 => 'Six sheets (two months each)',
];

require $templates . 'header.php';
?>

<div class="container py-4" style="max-width: 48rem;">
    <h1 class="h3 mb-3"><i class="fa-solid fa-print me-2 text-primary"></i>Print the year planner</h1>
    <p class="text-muted">Twelve months on paper, with the months across and the days down. Choose the paper your printer or print shop uses. The whole year fits on one sheet of any size; bigger paper shows more of each event's name.</p>

    <?php foreach ($problems as $problem): ?>
        <div class="alert alert-warning" role="alert"><?php echo $esc($problem); ?></div>
    <?php endforeach; ?>

    <form method="get" action="<?php echo $esc(Site::url('calendar/year-planner')); ?>">
        <input type="hidden" name="sent" value="1">
        <div class="row g-3">
            <div class="col-6">
                <label class="form-label" for="yp-month">Start from</label>
                <select class="form-select" id="yp-month" name="month">
                    <?php foreach ($monthNames as $number => $name): ?>
                        <option value="<?php echo $number; ?>"<?php echo $number === (int) $options['month'] ? ' selected' : ''; ?>><?php echo $esc($name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label" for="yp-year">Year</label>
                <input class="form-control" id="yp-year" name="year" type="number" min="1900" max="2200" value="<?php echo (int) $options['year']; ?>">
            </div>
            <div class="col-12">
                <label class="form-label" for="yp-sheets">Spread over</label>
                <select class="form-select" id="yp-sheets" name="sheets">
                    <?php foreach ($sheetWords as $number => $words): ?>
                        <option value="<?php echo $number; ?>"<?php echo $number === (int) $options['sheets'] ? ' selected' : ''; ?>><?php echo $esc($words); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label" for="yp-paper">Paper size</label>
                <select class="form-select" id="yp-paper" name="paper">
                    <?php foreach (array_keys(YearPlanner::PAPERS) as $paper): ?>
                        <option value="<?php echo $esc($paper); ?>"<?php echo $paper === $options['paper'] ? ' selected' : ''; ?>><?php echo $esc($paper); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label" for="yp-way">Which way round</label>
                <select class="form-select" id="yp-way" name="way">
                    <?php foreach (['auto' => 'Choose for me', 'landscape' => 'Landscape (wide)', 'portrait' => 'Portrait (tall)'] as $value => $words): ?>
                        <option value="<?php echo $esc($value); ?>"<?php echo $value === $options['way'] ? ' selected' : ''; ?>><?php echo $esc($words); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($categories !== []): ?>
                <fieldset class="col-12">
                    <legend class="form-label fs-6">Categories <span class="text-muted">(tick none for all of them)</span></legend>
                    <?php foreach ($categories as $category): $id = (int) $category['categoryID']; ?>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" name="cat[]" id="yp-cat-<?php echo $id; ?>" value="<?php echo $id; ?>"<?php echo in_array($id, $options['categories'], true) === true ? ' checked' : ''; ?>>
                            <label class="form-check-label" for="yp-cat-<?php echo $id; ?>"><?php echo $esc((string) $category['categoryName']); ?></label>
                        </div>
                    <?php endforeach; ?>
                </fieldset>
            <?php endif; ?>
            <div class="col-12">
                <?php foreach ([
                    'public'    => ['publicOnly', 'Only events everyone can see (for a public noticeboard)'],
                    'times'     => ['times', 'Show start times'],
                    'key'       => ['key', 'Show the key to the colours'],
                    'themes'    => ['themes', "Show each month's theme"],
                    'cancelled' => ['cancelled', 'Show cancelled and postponed events, crossed out'],
                ] as $name => [$option, $words]): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="<?php echo $esc($name); ?>" id="yp-<?php echo $esc($name); ?>" value="1"<?php echo $options[$option] === true ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="yp-<?php echo $esc($name); ?>"><?php echo $esc($words); ?></label>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="col-12 d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary" name="format" value="pdf"><i class="fa-solid fa-file-pdf me-1"></i>Download the PDF</button>
                <button type="submit" class="btn btn-outline-primary" name="format" value="print"><i class="fa-solid fa-print me-1"></i>Open a page to print</button>
                <a class="btn btn-link" href="<?php echo $esc(Site::url('calendar') . '?view=year'); ?>">Back to the calendar</a>
            </div>
        </div>
    </form>
</div>

<?php require $templates . 'footer.php'; ?>
