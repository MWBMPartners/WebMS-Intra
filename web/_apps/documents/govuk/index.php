<?php
// Path: _apps/documents/govuk/index.php
/**
 * -----------------------------------------------------------------------------
 * Documents — add a GOV.UK page 🇬🇧 (D-291, D-292; package U3)
 * -----------------------------------------------------------------------------
 * An administrator types a few words, presses Search, and chooses a page from
 * GOV.UK's own search (for example the Gift Aid or DBS guidance). Choosing one
 * adds it to the library as a link (`documents/govuk/save`).
 *
 * WHAT LEAVES THE PORTAL: the words typed, and only when Search is pressed
 * (a post with a form token, never when the page is merely opened). The box says
 * not to type anybody's name. Nothing about any member is sent.
 *
 * WHO: an administrator, as `documents/upload` (the capability `documents.link`
 * is for a person's own account files and is not widened). The search and the
 * page-details services must both be switched on for this organisation
 * (Admin, Integrations, UK government services); when either is off or withheld
 * the page says so and offers no box.
 *
 * Everything GOV.UK sends back is plain text from the library and is escaped
 * here; a link that is not a safe GOV.UK path never reaches this page.
 *
 * @package   Portal\Documents
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/291-uk-government-services-connection-area.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use MWBM\UkServices\GovUkSearch;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\DocumentLinks;
use Portal\Core\GovUkDocuments;
use Portal\Core\I18n;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\UkGovServices;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() !== true) {
    Router::renderError(403);
    return;
}

$db     = $mysqli;
$siteId = Site::id();
$esc    = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

$unavailable = GovUkDocuments::whyUnavailable($db, $siteId, true);
$words       = '';
$hits        = null;
$sentence    = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        http_response_code(400);
        exit('Bad request');
    }
    $words = is_string($_POST['q'] ?? null) === true ? trim((string) $_POST['q']) : '';
    if ($unavailable === null) {
        $outcome = UkGovServices::govUkSearch($db, $siteId, $words, 10);
        // Only a word is logged: never what was typed, never what came back.
        Logger::activity('GovUkSearched', 'Searched GOV.UK for a page to add: ' . ($outcome === null ? 'not-allowed' : $outcome->word));
        if ($outcome === null) {
            $sentence = 'The search is not available now.';
        } elseif ($outcome->ok !== true) {
            $sentence = $outcome->sentence();
        } else {
            $hits = (array) ($outcome->data['hits'] ?? []);
        }
    }
}

$categories = [];
$catStmt    = $db->prepare('SELECT `categoryID`, `categoryName` FROM `tblDocCategories` WHERE `siteID` = ? ORDER BY `sortOrder`, `categoryName`');
if ($catStmt !== false) {
    $catStmt->bind_param('i', $siteId);
    $catStmt->execute();
    $categories = $catStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $catStmt->close();
}

$pageTitle   = 'Add a GOV.UK page';
$pageSection = 'documents';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Documents' => Site::url('documents'), 'Add a GOV.UK page' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-landmark me-2"></i>Add a GOV.UK page</h1>
<p>Find a page of official guidance on the GOV.UK website and add it to the library as a link. The page itself stays on GOV.UK; this portal keeps only the link, its title, and when GOV.UK says it last changed.</p>
<p class="small text-muted">This is not part of the government and is not endorsed by it. Nothing checks these pages by itself: press &ldquo;Check for changes&rdquo; beside one in the library when you want to know whether GOV.UK has changed it.</p>

<?php if ($unavailable !== null): ?>
    <div class="alert alert-warning" data-govuk-unavailable><i class="fa-solid fa-circle-info me-2"></i><?php echo $esc($unavailable); ?></div>
<?php else: ?>
    <div class="card mb-4">
        <div class="card-body">
            <form method="post" action="<?php echo $esc(Site::url('documents/govuk')); ?>" class="row g-2 align-items-end">
                <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                <div class="col-12 col-md">
                    <label for="govuk-q" class="form-label">What are you looking for?</label>
                    <input id="govuk-q" type="search" name="q" class="form-control" maxlength="<?php echo (int) GovUkSearch::MAX_WORDS; ?>" required value="<?php echo $esc($words); ?>" placeholder="For example: Gift Aid">
                    <div class="form-text">The words you type are sent to GOV.UK when you press Search, and nowhere else. <strong>Do not type anybody&rsquo;s name.</strong></div>
                </div>
                <div class="col-auto"><button type="submit" class="btn btn-primary"><i class="fa-solid fa-magnifying-glass me-1"></i>Search GOV.UK</button></div>
            </form>
        </div>
    </div>

    <?php if ($sentence !== ''): ?>
        <div class="alert alert-danger" data-govuk-failed><?php echo $esc($sentence); ?></div>
    <?php endif; ?>

    <?php if ($hits !== null): ?>
        <?php if ($hits === []): ?>
            <div class="alert alert-info" data-govuk-nohits>GOV.UK found no pages for those words.</div>
        <?php else: ?>
            <div class="portal-data-list mb-3" data-govuk-results>
                <?php foreach ($hits as $hit): ?>
                    <?php
                    $hitPath    = (string) ($hit['path'] ?? '');
                    $hitUtc     = GovUkDocuments::utcFrom((string) ($hit['when'] ?? ''));
                    $hitAddress = DocumentLinks::govUkAddress($hitPath);
                    ?>
                    <div class="portal-data-row align-items-center">
                        <div class="col-12 col-md-7">
                            <strong><?php echo $esc((string) ($hit['title'] ?? '')); ?></strong>
                            <?php if (($hit['description'] ?? '') !== ''): ?><br><small class="text-muted"><?php echo $esc((string) $hit['description']); ?></small><?php endif; ?>
                            <?php if ($hitUtc !== null): ?><br><small class="text-muted">Last changed on GOV.UK <?php echo $esc(I18n::formatMomentDate($hitUtc . ' UTC', 'short')); ?></small><?php endif; ?>
                            <br><a class="small" href="<?php echo $esc($hitAddress); ?>" target="_blank" rel="noopener noreferrer">Read it on GOV.UK (opens in a new tab)</a>
                        </div>
                        <div class="col-12 col-md-5">
                            <form method="post" action="<?php echo $esc(Site::url('documents/govuk/save')); ?>" class="d-flex gap-2 justify-content-md-end">
                                <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                                <input type="hidden" name="path" value="<?php echo $esc($hitPath); ?>">
                                <?php if ($categories !== []): ?>
                                    <label class="visually-hidden" for="govuk-cat-<?php echo $esc(md5($hitPath)); ?>">Category</label>
                                    <select class="form-select form-select-sm w-auto" id="govuk-cat-<?php echo $esc(md5($hitPath)); ?>" name="categoryID">
                                        <option value="">Uncategorised</option>
                                        <?php foreach ($categories as $cat): ?>
                                            <option value="<?php echo (int) $cat['categoryID']; ?>"><?php echo $esc((string) $cat['categoryName']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php endif; ?>
                                <button type="submit" class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-plus me-1"></i>Add to library</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="small text-muted">Contains public sector information licensed under the Open Government Licence v3.0.</p>
        <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>

<p><a href="<?php echo $esc(Site::url('documents')); ?>" class="btn btn-outline-secondary">Back to Documents</a></p>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
