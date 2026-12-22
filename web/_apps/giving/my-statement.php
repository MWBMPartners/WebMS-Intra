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
$path = Giving::renderStatementPdf($siteId, $userId, $from, $to, (string) $year);
if ($path === false || is_file($path) === false) {
    http_response_code(500);
    header('Content-Type: text/plain');
    exit('Failed to generate statement.');
}

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="giving-statement-' . $year . '.pdf"');
header('Content-Length: ' . filesize($path));
readfile($path);
exit();
