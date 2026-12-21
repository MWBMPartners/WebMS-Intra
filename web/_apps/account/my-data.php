<?php
// Path: public_html/account/my-data.php
/**
 * Account — "What we hold about you" inventory + JSON download +
 * erasure-request kickoff.
 *
 * ADDRESSES: every redirect, link and form target here is built by
 * Router::url(), so it stays inside the organisation's own address. They
 * used to be written out ("/account/my-data"), which lands on the DEFAULT
 * organisation when organisations are told apart by the first part of the
 * address (roll-out package B2b, 12 October 2026; part of #536).
 * tools/audit-checks/check_site_aware_addresses.py holds this file to it.
 *
 * @package   Portal\Account
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/235
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\GdprEraser;
use Portal\Core\Router;

Auth::ensureSession();
Auth::requireLogin();

$userId   = (int) ($_SESSION['user_id'] ?? 0);
$inventory = GdprEraser::inventory($userId);
// 🧾 #929 (the owner's decision D-142): the care, DBS and children's check-in
//    records that carry this person's name as the WORKER who made them,
//    listed by kind, day and organisation only - never the other person's
//    name, notes, the time or the record's number (D-142; D-151 for records
//    in organisations the person cannot open here, which are counted). GdprEraser::recordsCarryingYourName()
//    is the ONE place they are found and worded; the full data copy
//    (`account/data-export`) asks it too.
$asWorker  = GdprEraser::recordsCarryingYourName($userId);

if (isset($_GET['download']) === true) {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="my-data-' . $userId . '.json"');
    echo json_encode([
        'generatedAt' => date('c'),
        'userID'      => $userId,
        // 🤖 The machine-readable file keeps `table` beside the plain `kind` on every
        //    row: a person moving their data to another system, or a developer reading
        //    it, can match a row to its table; the PAGE below shows only the words
        //    (DataKinds, #1138 item 9).
        'inventory'   => $inventory,
        'recordsCarryingYourName' => $asWorker,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit();
}

$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
$csrf = Auth::csrfToken();

$pageTitle   = 'My data';
$pageSection = 'account';
$breadcrumbs = ['Dashboard' => Router::url(''), 'My Account' => Router::url('account'), 'My data' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType !== '' ? $flashType : 'info', ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-solid fa-database me-2"></i>My data</h1>
<p class="text-secondary">Under UK GDPR Article 15 you have the right to a copy of personal data we hold about you, and under Article 17 you can request its deletion.</p>

<div class="card mb-3">
    <div class="card-header"><strong>What we hold</strong></div>
    <div class="card-body">
        <?php if (count($inventory) === 0): ?>
            <p class="text-muted mb-0">Nothing tracked outside your basic account row.</p>
        <?php else: ?>
            <div class="portal-data-list">
                <?php foreach ($inventory as $row): ?>
                    <?php if (($row['couldNotRead'] ?? false) === true): ?>
                        <?php // 🚧 #1012: a kind of record whose read FAILED (any error but "no such table").
                              //    It used to be left off this list, which reads exactly like "nothing held".
                              //    No count and no "would be" words: neither is known. The sentence is
                              //    GdprEraser::INVENTORY_COULD_NOT_READ, also in the JSON download's `note`. ?>
                        <div class="row py-2 border-bottom small" data-inventory-could-not-read>
                            <div class="col-md-4" data-inventory-kind><?php echo htmlspecialchars((string) $row['kind'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="col-md-1 text-end"><strong>?</strong></div>
                            <div class="col-md-2"><span class="badge text-wrap text-start bg-warning text-dark">could not be read just now</span></div>
                            <div class="col-md-5 text-muted"><?php echo htmlspecialchars((string) $row['note'], ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                        <?php continue; ?>
                    <?php endif; ?>
                    <div class="row py-2 border-bottom small">
                        <div class="col-md-4" data-inventory-kind><?php echo htmlspecialchars((string) $row['kind'], ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-md-1 text-end"><strong><?php echo (int) $row['rows']; ?></strong></div>
                        <?php // 🗣️ #927: this badge printed the instruction's own word ("anonymise"), which beside an
                              //    expense claim read as "made anonymous" while the claim keeps the
                              //    account number on purpose (D-113). It prints the same words as Request
                              //    erasure now, from GdprEraser::inventoryWords(), which asks whether the
                              //    number stays. `text-wrap`: a badge does not wrap by default, and these
                              //    words are longer than the old one. `true` frames them as what WOULD
                              //    happen: this page lists what is held NOW, and bare words ("deleted")
                              //    told a member something untrue about the present (#927 check round 1). ?>
                        <div class="col-md-2"><span class="badge text-wrap text-start bg-<?php echo $row['action'] === 'delete' ? 'danger' : 'secondary'; ?>"><?php echo htmlspecialchars(GdprEraser::inventoryWords($row, true), ENT_QUOTES, 'UTF-8'); ?></span></div>
                        <div class="col-md-5 text-muted"><?php echo htmlspecialchars((string) ($row['reason'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php
// 🧾 #929 (D-142): drawn only when there is something to say, so a member who
//    made none of these records sees nothing new. Every value printed is one
//    of GdprEraser's own fixed words, a stored date, or an organisation's
//    name - nothing about the other person can reach this card, because the
//    method never reads it. No table names here either: the rows above say each
//    kind in plain words (DataKinds, #1135).
if ($asWorker['records'] !== [] || $asWorker['notListed'] > 0 || $asWorker['couldNotRead'] !== []):
?>
<div class="card mb-3" data-records-carrying-your-name>
    <div class="card-header"><strong>Records that carry your name as the person who made them</strong></div>
    <div class="card-body">
        <p class="small text-secondary" data-records-about><?php echo htmlspecialchars($asWorker['about'], ENT_QUOTES, 'UTF-8'); ?></p>
        <?php if ($asWorker['records'] !== []): ?>
            <div class="portal-data-list">
                <?php foreach ($asWorker['records'] as $record): ?>
                    <div class="row py-2 border-bottom small" data-record-kind="<?php echo htmlspecialchars($record['kind'], ENT_QUOTES, 'UTF-8'); ?>">
                        <div class="col-md-3"><strong><?php echo htmlspecialchars($record['what'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                        <div class="col-md-2"><?php echo htmlspecialchars((string) ($record['day'] ?? 'No date recorded'), ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-md-2 text-muted"><?php echo htmlspecialchars($record['organisation'] ?? 'Not held against an organisation', ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-md-5 text-muted"><?php echo htmlspecialchars($record['yourPart'], ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($asWorker['notListedWords'] !== null): ?>
            <p class="small text-muted mt-2 mb-0" data-records-not-listed><?php echo htmlspecialchars($asWorker['notListedWords'], ENT_QUOTES, 'UTF-8'); ?></p>
        <?php endif; ?>
        <?php if ($asWorker['couldNotRead'] !== []): ?>
            <?php // Pinned by section O of tools/erasure-pages-selftest.php, which drives both ways a read can fail. ?>
            <p class="small text-warning mt-2 mb-0" data-records-could-not-read>Some of these records could not be read just now, so this list may be incomplete. Please try again later.</p>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="d-flex flex-wrap gap-2">
    <a class="btn btn-outline-primary" href="<?php echo htmlspecialchars(Router::url('account/data-export'), ENT_QUOTES, 'UTF-8'); ?>?format=print" data-printable-copy><i class="fa-solid fa-print me-1"></i>Printable copy</a>
    <a class="btn btn-outline-primary" href="<?php echo htmlspecialchars(Router::url('account/my-data'), ENT_QUOTES, 'UTF-8'); ?>?download=1"><i class="fa-solid fa-download me-1"></i>Download as JSON</a>
    <a class="btn btn-outline-danger" href="<?php echo htmlspecialchars(Router::url('account/erasure-request'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-trash me-1"></i>Request erasure</a>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
