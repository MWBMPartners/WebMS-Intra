<?php
// Path: public_html/giving/my-statement.php
/**
 * Giving — generate + stream the year-end statement PDF for the current user.
 *
 * @package   Portal\Giving
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/266
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\Giving;
use Portal\Core\Logger;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
// 📅 The year is a whole number from a request, so a non-text value (?year[]=1)
//    is treated as "no year given", and a year that has not started yet is refused.
$yearAsked = $_GET['year'] ?? null;
$year      = is_string($yearAsked) === true && ctype_digit($yearAsked) === true ? (int) $yearAsked : (int) date('Y');
if ($year < 2000 || $year > (int) date('Y')) {
    $year = (int) date('Y');
}

// 📅 Self-service stays calendar-year-only; the bulk treasurer page (#440)
// is where an arbitrary from/to range (e.g. a UK tax year) is available.
// Both paths funnel through the SAME renderer, so this is just a year →
// from/to/label mapping — the output bytes are identical either way.
$from = $year . '-01-01';
$to   = $year . '-12-31';
// The PDF library can also throw, so both ways of failing reach the same page.
try {
    $path = Giving::renderStatementPdf($siteId, $userId, $from, $to, (string) $year);
} catch (\Throwable $e) {
    Logger::errorPlatform('dompdf', 'Error', 'GIVING_STATEMENT_PDF', 'A giving statement PDF could not be made', get_class($e));
    $path = false;
}
if ($path === false || is_file($path) === false) {
    // #614: a whole page that says what to do, not a bare line of text.
    http_response_code(503);
    $pageTitle   = 'Giving statement';
    $pageSection = 'giving';
    $breadcrumbs = ['Dashboard' => Site::url(''), 'Giving' => Site::url('giving'), 'Statement' => ''];
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
    ?>
    <h1 class="mb-3">Giving statement</h1>
    <div class="alert alert-warning" role="alert" data-statement-failed>
        <p class="mb-1">Statements cannot be made at the moment. Nothing is wrong with your gifts.</p>
        <p class="mb-0">Please tell an administrator, and try again later.</p>
    </div>
    <p><a href="<?php echo htmlspecialchars(Site::url('giving'), ENT_QUOTES, 'UTF-8'); ?>">Back to Giving</a></p>
    <?php
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
    exit();
}

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="giving-statement-' . $year . '.pdf"');
header('Content-Length: ' . filesize($path));
readfile($path);
exit();
