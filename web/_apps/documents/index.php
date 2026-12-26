<?php
// Path: public_html/documents/index.php
/**
 * -----------------------------------------------------------------------------
 * Documents — File Library Listing
 * -----------------------------------------------------------------------------
 * Displays uploaded documents grouped by category with download links.
 * Supports filtering by category.
 *
 * @package   Portal\Documents
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.9.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/90
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\DocumentLinks;
use Portal\Core\GovUkDocuments;
use Portal\Core\I18n;
use Portal\Core\LinkedFiles;
use Portal\Core\ListSearch;
use Portal\Core\Site;

Auth::ensureSession();
if (Auth::check() === false) {
    Auth::requireLogin();
    return;
}

// 📌 Page metadata
$pageTitle   = 'Documents';
$pageSection = 'documents';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Documents' => ''];

$siteId    = Site::id();
// 🇬🇧 "Add a GOV.UK page" is offered to an administrator only while the two services behind it are usable
//    for this organisation (the rule is asked, not copied). Nothing is contacted by asking.
$offerGovUk = App::isAdmin() === true && GovUkDocuments::whyUnavailable(App::db(), Site::id(), true) === null;
$filterCat = isset($_GET['cat']) && is_string($_GET['cat']) === true ? (int) $_GET['cat'] : null;
// 🔎 A search word (M17): ANDed onto the page's own published-and-not-deleted
//    rule below, never instead of it. Its % and _ are escaped, so they match
//    only themselves.
$q         = ListSearch::termFrom($_GET['q'] ?? null);
$qSql      = $q === '' ? '' : "AND (d.title LIKE ? ESCAPE '\\\\' OR d.description LIKE ? ESCAPE '\\\\') ";
$qLike     = ListSearch::likePattern($q);

// 📋 Fetch categories
$categories = [];
$catStmt = $mysqli->prepare(
    'SELECT * FROM tblDocCategories WHERE siteID = ? ORDER BY sortOrder, categoryName'
);
if ($catStmt !== false) {
    $catStmt->bind_param('i', $siteId);
    $catStmt->execute();
    $catResult = $catStmt->get_result();
    while ($row = $catResult->fetch_assoc()) {
        $categories[] = $row;
    }
    $catStmt->close();
}

// 📋 Fetch documents
$documents = [];
if ($filterCat !== null) {
    $docStmt = $mysqli->prepare(
        'SELECT d.*, c.categoryName, u.fullName AS uploaderName, l.provider AS linkProvider, l.sharingVerdict AS linkVerdict, l.sharingCheckedAtUtc AS linkCheckedAt FROM tblDocuments d '
        . 'LEFT JOIN tblDocumentLinks l ON l.documentID = d.documentID '
        . 'LEFT JOIN tblDocCategories c ON c.categoryID = d.categoryID '
        . 'LEFT JOIN tblUsers u ON u.userID = d.uploadedByID '
        . 'WHERE d.siteID = ? AND d.isPublished = 1 AND d.isDeleted = 0 AND d.categoryID = ? ' . $qSql
        . 'ORDER BY d.title'
    );
    if ($docStmt !== false) {
        if ($q === '') {
            $docStmt->bind_param('ii', $siteId, $filterCat);
        } else {
            $docStmt->bind_param('iiss', $siteId, $filterCat, $qLike, $qLike);
        }
        $docStmt->execute();
        $docResult = $docStmt->get_result();
        while ($row = $docResult->fetch_assoc()) {
            $documents[] = $row;
        }
        $docStmt->close();
    }
} else {
    $docStmt = $mysqli->prepare(
        'SELECT d.*, c.categoryName, u.fullName AS uploaderName, l.provider AS linkProvider, l.sharingVerdict AS linkVerdict, l.sharingCheckedAtUtc AS linkCheckedAt FROM tblDocuments d '
        . 'LEFT JOIN tblDocumentLinks l ON l.documentID = d.documentID '
        . 'LEFT JOIN tblDocCategories c ON c.categoryID = d.categoryID '
        . 'LEFT JOIN tblUsers u ON u.userID = d.uploadedByID '
        . 'WHERE d.siteID = ? AND d.isPublished = 1 AND d.isDeleted = 0 ' . $qSql
        . 'ORDER BY c.sortOrder, c.categoryName, d.title'
    );
    if ($docStmt !== false) {
        if ($q === '') {
            $docStmt->bind_param('i', $siteId);
        } else {
            $docStmt->bind_param('iss', $siteId, $qLike, $qLike);
        }
        $docStmt->execute();
        $docResult = $docStmt->get_result();
        while ($row = $docResult->fetch_assoc()) {
            $documents[] = $row;
        }
        $docStmt->close();
    }
}

// 📊 Group documents by category
$grouped = [];
foreach ($documents as $doc) {
    $catName = $doc['categoryName'] ?? 'Uncategorised';
    $grouped[$catName][] = $doc;
}

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- 📁 Document Library -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-folder-open me-2"></i>Documents</h1>
    <?php if (App::isAdmin() === true): ?>
        <div class="d-flex gap-2">
            <?php if (LinkedFiles::readyProviders(App::db(), Site::id()) !== []): ?>
                <a href="<?php echo htmlspecialchars(Site::url('documents/link'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary order-last">
                    <i class="fa-solid fa-link me-1"></i>Link a file
                </a>
            <?php endif; ?>
            <?php if ($offerGovUk === true): ?>
                <a href="<?php echo htmlspecialchars(Site::url('documents/govuk'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary order-last">
                    <i class="fa-solid fa-landmark me-1"></i>Add a GOV.UK page
                </a>
            <?php endif; ?>
            <a href="<?php echo htmlspecialchars(Site::url('documents/categories'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">
                <i class="fa-solid fa-folder me-1"></i>Categories
            </a>
            <a href="<?php echo htmlspecialchars(Site::url('documents/upload'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary">
                <i class="fa-solid fa-plus me-1"></i>Add document
            </a>
        </div>
    <?php endif; ?>
    <?php if (App::isAdmin() === false && App::can(Capabilities::DOCUMENTS_LINK) === true && LinkedFiles::readyProviders(App::db(), Site::id()) !== []): ?>
        <div class="d-flex gap-2">
            <a href="<?php echo htmlspecialchars(Site::url('documents/link'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary">
                <i class="fa-solid fa-link me-1"></i>Link a file
            </a>
        </div>
    <?php endif; ?>
</div>

<!-- 🔎 Search -->
<form method="get" action="<?php echo htmlspecialchars(Site::url('documents'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 mb-3" role="search">
    <?php if ($filterCat !== null): ?><input type="hidden" name="cat" value="<?php echo (int) $filterCat; ?>"><?php endif; ?>
    <div class="col-auto"><label for="doc-q" class="visually-hidden">Search documents</label><input id="doc-q" type="search" name="q" maxlength="<?php echo (int) ListSearch::MAX_LENGTH; ?>" class="form-control form-control-sm" placeholder="Search titles and descriptions" value="<?php echo htmlspecialchars($q, ENT_QUOTES, 'UTF-8'); ?>"></div>
    <div class="col-auto"><button type="submit" class="btn btn-outline-secondary btn-sm">Search</button></div>
    <?php if ($q !== ''): ?><div class="col-auto"><a class="btn btn-link btn-sm" href="<?php echo htmlspecialchars(Site::url('documents'), ENT_QUOTES, 'UTF-8'); ?><?php echo $filterCat !== null ? '?cat=' . (int) $filterCat : ''; ?>">Clear search</a></div><?php endif; ?>
</form>

<!-- 🏷️ Category filter -->
<?php if (count($categories) > 0): ?>
    <div class="mb-4">
        <a href="<?php echo htmlspecialchars(Site::url('documents'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm <?php echo ($filterCat === null ? 'btn-primary' : 'btn-outline-primary'); ?> me-1">All</a>
        <?php foreach ($categories as $cat): ?>
            <a href="<?php echo htmlspecialchars(Site::url('documents'), ENT_QUOTES, 'UTF-8'); ?>?cat=<?php echo (int) $cat['categoryID']; ?>"
               class="btn btn-sm <?php echo ($filterCat === (int) $cat['categoryID'] ? 'btn-primary' : 'btn-outline-primary'); ?> me-1 mb-1">
                <?php echo htmlspecialchars($cat['categoryName'], ENT_QUOTES, 'UTF-8'); ?>
            </a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if (count($documents) > 0 && count(array_filter($documents, static fn (array $d): bool => ($d['kind'] ?? 'file') === 'link' && ($d['linkService'] ?? '') !== 'govuk')) > 0): ?>
    <p class="small text-muted"><i class="fa-solid fa-link me-1"></i>Documents marked with a SharePoint, OneDrive or Google Drive icon open in that service. <?php echo htmlspecialchars(DocumentLinks::ACCESS_NOTE, ENT_QUOTES, 'UTF-8'); ?></p>
<?php endif; ?>
<?php if (count(array_filter($documents, static fn (array $d): bool => ($d['kind'] ?? 'file') === 'link' && ($d['linkService'] ?? '') === 'govuk')) > 0): ?>
    <p class="small text-muted"><i class="fa-solid fa-landmark me-1"></i>Documents marked GOV.UK are pages on the government's website. <?php echo htmlspecialchars(DocumentLinks::GOVUK_NOTE, ENT_QUOTES, 'UTF-8'); ?></p>
<?php endif; ?>

<?php if (count($documents) === 0): ?>
    <div class="alert alert-info">
        <i class="fa-solid fa-info-circle me-2"></i><?php echo $q !== '' ? 'No documents match that search.' : 'No documents available.'; ?>
    </div>
<?php else: ?>
    <?php foreach ($grouped as $catName => $docs): ?>
        <h5 class="mt-4 mb-3">
            <i class="fa-solid fa-folder text-warning me-1"></i>
            <?php echo htmlspecialchars($catName, ENT_QUOTES, 'UTF-8'); ?>
            <span class="badge bg-secondary ms-1"><?php echo count($docs); ?></span>
        </h5>
        <div class="portal-data-list mb-3">
            <?php foreach ($docs as $doc): ?>
                <?php
                // 🔗 Two kinds of link: one added from the person's own OneDrive or Google Drive (a
                //    tblDocumentLinks row, D-253) and one whose address was pasted in (its kind is link).
                $isAccountLink = $doc['linkProvider'] !== null;
                $sizeKb = round((int) $doc['fileSize'] / 1024);
                $sizeDisplay = $sizeKb >= 1024 ? round($sizeKb / 1024, 1) . ' MB' : $sizeKb . ' KB';
                $iconMap = [
                    'application/pdf' => 'fa-file-pdf text-danger',
                    'application/msword' => 'fa-file-word text-primary',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'fa-file-word text-primary',
                    'application/vnd.ms-excel' => 'fa-file-excel text-success',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'fa-file-excel text-success',
                    'application/vnd.ms-powerpoint' => 'fa-file-powerpoint text-warning',
                    'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'fa-file-powerpoint text-warning',
                    'image/jpeg' => 'fa-file-image text-info',
                    'image/png' => 'fa-file-image text-info',
                    'text/plain' => 'fa-file-lines text-muted',
                ];
                $fileIcon = $iconMap[$doc['mimeType'] ?? ''] ?? 'fa-file text-muted';
                // 🔗 A linked document (SharePoint / OneDrive / Google Drive): no size, its own icon, and an
                //    "open" button to the other service. The stored address is judged AGAIN here, so a row edited
                //    by hand can never become a dangerous link.
                $isPasted    = ($doc['kind'] ?? 'file') === 'link';
                $isLink      = $isPasted === true || $isAccountLink === true;
                $linkOpenUrl = $isPasted === true ? DocumentLinks::openAddress($doc['linkUrl'] ?? null) : null;
                $isGovUk     = $isPasted === true && ($doc['linkService'] ?? '') === 'govuk';
                // 🇬🇧 A pasted GOV.UK address with a query part (after ?) cannot be checked, so it gets no check button.
                $govUkCheckable = $isGovUk === true && DocumentLinks::govUkPathOf($doc['linkUrl'] ?? null) !== null;
                $openNote    = $isGovUk === true ? DocumentLinks::GOVUK_NOTE : DocumentLinks::ACCESS_NOTE;
                if ($isPasted === true) {
                    $fileIcon = DocumentLinks::icon($doc['linkService'] ?? null);
                    $sizeDisplay = DocumentLinks::serviceName($doc['linkService'] ?? null);
                }
                ?>
                <div class="portal-data-row align-items-center">
                    <div class="col-6 col-md-5">
                        <i class="fa-solid <?php echo $fileIcon; ?> me-2"></i>
                        <strong><?php echo htmlspecialchars($doc['title'], ENT_QUOTES, 'UTF-8'); ?></strong>
                        <?php if ($doc['description'] !== null && $doc['description'] !== ''): ?>
                            <br><small class="text-muted"><?php echo htmlspecialchars($doc['description'], ENT_QUOTES, 'UTF-8'); ?></small>
                        <?php endif; ?>
                    </div>
                    <div class="col-3 col-md-2 small text-muted">
                        <?php echo htmlspecialchars($sizeDisplay, ENT_QUOTES, 'UTF-8'); ?>
                        <?php if ($isLink === true): ?>
                            <br><span class="badge bg-info text-dark">Link</span>
                            <?php if ($isGovUk === true): ?>
                                <?php // 🇬🇧 What GOV.UK last said about this page. Members see the date; an administrator also sees the state of the last check. ?>
                                <?php if (($doc['sourceChangedAtUtc'] ?? null) !== null): ?>
                                    <br><span data-govuk-changed>Changed on GOV.UK <?php echo htmlspecialchars(I18n::formatMomentDate((string) $doc['sourceChangedAtUtc'] . ' UTC', 'short'), ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php endif; ?>
                                <?php if (App::isAdmin() === true): ?>
                                    <br><span class="badge <?php echo in_array((string) ($doc['sourceState'] ?? ''), ['withdrawn', 'moved', 'gone', 'changed'], true) === true ? 'bg-warning text-dark' : 'bg-light text-dark border'; ?>" data-govuk-state="<?php echo htmlspecialchars((string) ($doc['sourceState'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(GovUkDocuments::stateWords($doc['sourceState'] ?? null), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php if (($doc['sourceCheckedAtUtc'] ?? null) !== null): ?>
                                        <br><span>Checked <?php echo htmlspecialchars(I18n::formatMomentDate((string) $doc['sourceCheckedAtUtc'] . ' UTC', 'short'), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php $verdictLabel = LinkedFiles::shortLabelFor((string) $doc['linkVerdict']); ?>
                            <?php if ($verdictLabel !== ''): ?>
                                <br><span class="badge bg-warning text-dark" title="Checked <?php echo htmlspecialchars(I18n::formatMomentDate((string) $doc['linkCheckedAt'] . ' UTC', 'short'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($verdictLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <div class="col-3 col-md-3 small text-muted d-none d-md-block">
                        <?php echo htmlspecialchars(I18n::formatMomentDate($doc['createdAt'], 'short'), ENT_QUOTES, 'UTF-8'); ?>
                        <?php if ($doc['uploaderName'] !== null): ?>
                            — <?php echo htmlspecialchars($doc['uploaderName'], ENT_QUOTES, 'UTF-8'); ?>
                        <?php endif; ?>
                    </div>
                    <div class="col-3 col-md-2 text-end">
                        <?php if ($isPasted === true): ?>
                            <?php if ($linkOpenUrl !== null): ?>
                                <a href="<?php echo htmlspecialchars($linkOpenUrl, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer"
                                   class="btn btn-sm btn-outline-primary"
                                   title="Open in <?php echo htmlspecialchars($sizeDisplay, ENT_QUOTES, 'UTF-8'); ?>. <?php echo htmlspecialchars($openNote, ENT_QUOTES, 'UTF-8'); ?>"
                                   aria-label="Open <?php echo htmlspecialchars((string) $doc['title'], ENT_QUOTES, 'UTF-8'); ?> in <?php echo htmlspecialchars($sizeDisplay, ENT_QUOTES, 'UTF-8'); ?> (opens in a new tab)">
                                    <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
                                </a>
                            <?php endif; ?>
                        <?php else: ?>
                        <a href="<?php echo htmlspecialchars(Site::url('documents/download'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $doc['documentID']; ?>" class="btn btn-sm btn-outline-primary" title="<?php echo $isAccountLink === true ? 'Open the linked file' : 'Download'; ?>" aria-label="<?php echo $isAccountLink === true ? 'Open the linked file' : 'Download'; ?>: <?php echo htmlspecialchars((string) $doc['title'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo $isAccountLink === true ? ' rel="noopener noreferrer"' : ''; ?>>
                            <i class="fa-solid <?php echo $isAccountLink === true ? 'fa-arrow-up-right-from-square' : 'fa-download'; ?>" aria-hidden="true"></i>
                        </a>
                        <?php endif; ?>
                        <?php if ($govUkCheckable === true && App::isAdmin() === true): ?>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('documents/govuk/recheck'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="documentID" value="<?php echo (int) $doc['documentID']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-secondary" title="Ask GOV.UK whether this page has changed" aria-label="Check for changes: <?php echo htmlspecialchars((string) $doc['title'], ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-rotate" aria-hidden="true"></i></button>
                            </form>
                        <?php endif; ?>
                        <?php if ($isAccountLink === true && (App::isAdmin() === true || App::can(Capabilities::DOCUMENTS_LINK) === true)): ?>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('documents/link/recheck'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="documentID" value="<?php echo (int) $doc['documentID']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-secondary" title="Check again who can open it" aria-label="Check again who can open <?php echo htmlspecialchars((string) $doc['title'], ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i></button>
                            </form>
                        <?php endif; ?>
                        <?php if (App::isAdmin() === true): ?>
                            <!-- ✏️ Edit metadata (#gap-fix D6) — opens the shared #docEditModal below,
                                 populated from these data-* attributes; index.php previously exposed
                                 only Download/Delete even though api/update.php already supported it. -->
                            <button type="button" class="btn btn-sm btn-outline-secondary portal-doc-edit-btn" title="Edit" aria-label="Edit <?php echo htmlspecialchars((string) $doc['title'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-doc-id="<?php echo (int) $doc['documentID']; ?>"
                                    data-doc-title="<?php echo htmlspecialchars($doc['title'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-doc-description="<?php echo htmlspecialchars((string) ($doc['description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                    data-doc-category-id="<?php echo $doc['categoryID'] !== null ? (int) $doc['categoryID'] : ''; ?>"
                                    data-doc-published="<?php echo ((int) $doc['isPublished'] === 1) ? '1' : '0'; ?>">
                                <i class="fa-solid fa-pen" aria-hidden="true"></i>
                            </button>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('documents/delete'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline" data-confirm="Delete this document?" data-confirm-destructive="true">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="documentID" value="<?php echo (int) $doc['documentID']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete" aria-label="Delete <?php echo htmlspecialchars((string) $doc['title'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php if (App::isAdmin() === true): ?>
<!-- ✏️ Shared "Edit document" modal (#gap-fix D6). Populated per-row by
     portal-doc-edit-btn's data-* attributes; submits JSON to the existing
     dual-mode (bearer OR admin session + CSRF) api/documents/update.php via
     window.Portal.fetch (portal.js — global on every page), so this reuses
     the SAME title/description/categoryID/isPublished validation the REST
     API already enforces rather than duplicating it in a new handler. -->
<div class="modal fade" id="docEditModal" tabindex="-1" aria-labelledby="docEditModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-fullscreen-sm-down">
        <div class="modal-content">
            <form id="docEditForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="docEditModalLabel">Edit document</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="docEditId" value="">
                    <div class="mb-3">
                        <label class="form-label" for="docEditTitle">Title</label>
                        <input type="text" class="form-control" id="docEditTitle" maxlength="255" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="docEditDescription">Description</label>
                        <textarea class="form-control" id="docEditDescription" rows="3"></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="docEditCategory">Category</label>
                        <select class="form-select" id="docEditCategory">
                            <option value="">— Uncategorised —</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo (int) $cat['categoryID']; ?>">
                                    <?php echo htmlspecialchars($cat['categoryName'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" id="docEditPublished">
                        <label class="form-check-label" for="docEditPublished">Published</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
document.addEventListener('DOMContentLoaded', function () {
    var modalEl = document.getElementById('docEditModal');
    if (!modalEl || !window.bootstrap) {
        return;
    }
    var modal = new bootstrap.Modal(modalEl);
    var form  = document.getElementById('docEditForm');

    // 🖱️ Open + populate the modal from the clicked row's data-* attributes.
    document.querySelectorAll('.portal-doc-edit-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('docEditId').value = btn.getAttribute('data-doc-id') || '';
            document.getElementById('docEditTitle').value = btn.getAttribute('data-doc-title') || '';
            document.getElementById('docEditDescription').value = btn.getAttribute('data-doc-description') || '';
            document.getElementById('docEditCategory').value = btn.getAttribute('data-doc-category-id') || '';
            document.getElementById('docEditPublished').checked = btn.getAttribute('data-doc-published') === '1';
            modal.show();
        });
    });

    // 💾 Submit — JSON body via window.Portal.fetch (adds X-CSRF-Token from
    // the page's csrf-token meta tag automatically; see portal.js).
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var id = document.getElementById('docEditId').value;
        if (!id) {
            return;
        }
        var categoryVal = document.getElementById('docEditCategory').value;
        var payload = {
            title: document.getElementById('docEditTitle').value,
            description: document.getElementById('docEditDescription').value,
            categoryID: categoryVal === '' ? null : parseInt(categoryVal, 10),
            isPublished: document.getElementById('docEditPublished').checked
        };

        window.Portal.fetch(
            '<?php echo \Portal\Core\Router::urlForScript('api/documents/update'); ?>?id=' + encodeURIComponent(id),
            { method: 'POST', body: payload },
            function () {
                if (window.Portal.toast) {
                    window.Portal.toast('Document updated.', 'success');
                }
                window.location.reload();
            },
            function (message) {
                if (window.Portal.toast) {
                    window.Portal.toast('Update failed: ' + message, 'danger');
                } else {
                    window.alert('Update failed: ' + message);
                }
            }
        );
    });
});
</script>
<?php endif; ?>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
