<?php
// Path: _apps/worship/plan.php
/**
 * -----------------------------------------------------------------------------
 * Worship — Service Plan view/edit 🎶 (#308 Phase 1)
 * -----------------------------------------------------------------------------
 * Single-plan editor. Plan-level metadata (name, notes, optional event
 * binding, archive toggle) + ordered item list with add/remove/reorder
 * (forms only in Phase 1; SortableJS drag-and-drop is Phase 2 polish).
 *
 * Write ACL: admin OR Auth::isCoordinatorOf(planEventID).
 *   • Free-floating template plans (eventID NULL) are admin-only.
 *   • Event-bound plans are editable by the event's coordinator.
 *
 * Read ACL: any logged-in user.
 *
 * @package   Portal\Worship
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/308
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AppRegistry;
use Portal\Core\Asset;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\Router;
use Portal\Core\ServicePlanLink;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$siteId = Site::id();
$isNew  = ($_GET['new'] ?? '') === '1';
$planId = (int) ($_GET['id'] ?? 0);

$plan  = null;
$items = [];

if ($isNew === true) {
    $plan = [
        'planID' => 0, 'name' => '', 'notes' => '',
        'isActive' => 1, 'eventID' => null, 'eventName' => null,
    ];
} elseif ($planId > 0) {
    // 👁️ EventVisibility (#514 D5, fix round 1: checker finding 2b). Today this page never
    // prints $plan['eventName'] — only worship/plans.php's list does — but excluding an imported
    // event's name here too closes the gap before any future change to this file starts printing
    // it without re-discovering the rule. The eventID link itself is untouched.
    $stmt = $mysqli->prepare(
        'SELECT p.planID, p.name, p.notes, p.isActive, p.eventID, e.eventName '
        . 'FROM tblServicePlans p '
        . 'LEFT JOIN tblEvents e ON e.eventID = p.eventID AND e.externalFeedID IS NULL '
        . 'WHERE p.planID = ? AND p.siteID = ?'
    );
    $stmt->bind_param('ii', $planId, $siteId);
    $stmt->execute();
    $plan = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();

    if ($plan !== null) {
        $stmt = $mysqli->prepare(
            'SELECT i.itemID, i.sortOrder, i.itemType, i.songID, i.slideTitle, i.slideBody, i.slideNotes, s.title AS songTitle '
            . 'FROM tblServicePlanItems i LEFT JOIN tblSongs s ON s.songID = i.songID '
            . 'WHERE i.planID = ? ORDER BY i.sortOrder, i.itemID'
        );
        $stmt->bind_param('i', $planId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($r = $result->fetch_assoc()) { $items[] = $r; }
        $stmt->close();
    }
}
if ($plan === null) { http_response_code(404); exit('Plan not found.'); }

// 🛡️ Write ACL — admin OR coordinator of the bound event.
$canWrite = App::isAdmin() === true;
if ($canWrite === false && !empty($plan['eventID'])) {
    $canWrite = Auth::isCoordinatorOf((int) $plan['eventID']);
}
// New plans: only admins create free-floating templates. Coordinator-created
// event-bound plans flow through the save handler which enforces the event
// gate at insert time.
if ($isNew === true && App::isAdmin() === false) {
    // Allow coordinator to create a plan IF they later bind it to an event
    // they coordinate. Save handler re-checks. Read-side: render the form.
    $canWrite = true;
}

// -----------------------------------------------------------------------------
// 🎶 Gap #6 bridge (#442) — paired run-sheet summary, if any. Guarded exactly
// like the venue-overlay resilience precedent (calendar/index.php):
// AppRegistry::isEnabled() short-circuit + try/catch, so a disabled
// service-plans app, a not-yet-migrated column, or ANY resolver exception
// leaves the panel empty and this page renders unchanged. New plans
// (isNew=true, no planID yet) have nothing to pair, so this only resolves
// for an existing plan.
// -----------------------------------------------------------------------------
$runSheetLink       = null;
$runSheetCandidates = [];
// Linking writes the service plan too, so the control is drawn only for
// somebody worship/plan-link.php would accept.
$canLinkRunSheet = $canWrite === true
    && (App::isAdmin() === true || App::can(Capabilities::SERVICE_PLANS_EDIT) === true);
if ($isNew !== true && AppRegistry::isEnabled('service-plans') === true) {
    try {
        $runSheetLink = ServicePlanLink::runSheetForWorshipPlan((int) $plan['planID'], $siteId);
        if ($runSheetLink === null && $canLinkRunSheet === true) {
            $runSheetCandidates = ServicePlanLink::candidatesForWorshipPlan(
                $siteId,
                $plan['eventID'] !== null ? (int) $plan['eventID'] : null
            );
        }
    } catch (\Throwable $e) {
        error_log('Worship run-sheet panel failed: ' . $e->getMessage());
        $runSheetLink       = null;
        $runSheetCandidates = [];
    }
}

// 🎵 Song pool for the inline "Add song slide" dropdown.
$songs = [];
$stmt = $mysqli->prepare(
    'SELECT songID, title FROM tblSongs WHERE siteID = ? AND isActive = 1 ORDER BY title LIMIT 200'
);
$stmt->bind_param('i', $siteId);
$stmt->execute();
$result = $stmt->get_result();
while ($r = $result->fetch_assoc()) { $songs[] = $r; }
$stmt->close();

// 📅 The events a presentation can be tied to, by name. This used to be a box
//    asking for the event's number. An administrator is offered the
//    organisation's events, anybody else the events they coordinate; the event
//    it is already tied to is always in the list, or saving would untie it.
//    plan-save.php still decides what is accepted.
$eventChoices = [];
if ($canWrite === true) {
    $viewerId = (int) ($_SESSION['user_id'] ?? 0);
    $adminFlag = App::isAdmin() === true ? 1 : 0;
    $currentEventId = $plan['eventID'] !== null ? (int) $plan['eventID'] : 0;
    $stmt = $mysqli->prepare(
        'SELECT `e`.`eventID`, `e`.`eventName`, `e`.`startDateTime` FROM `tblEvents` `e` '
        . 'WHERE `e`.`siteID` = ? AND `e`.`isDeleted` = 0 AND `e`.`externalFeedID` IS NULL '
        . '  AND (`e`.`eventID` = ? OR (`e`.`startDateTime` >= DATE_SUB(NOW(), INTERVAL 30 DAY) '
        . '       AND (? = 1 OR EXISTS (SELECT 1 FROM `tblEventCoordinators` `ec` '
        . '            WHERE `ec`.`eventID` = `e`.`eventID` AND `ec`.`userID` = ? AND `ec`.`revokedAt` IS NULL)))) '
        . 'ORDER BY (`e`.`eventID` = ?) DESC, `e`.`startDateTime` LIMIT 200'
    );
    $stmt->bind_param('iiiii', $siteId, $currentEventId, $adminFlag, $viewerId, $currentEventId);
    $stmt->execute();
    $eventChoices = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}
// An event that has been removed, or that came from an outside calendar, is not
// in the list above. It still needs an option of its own, or the box would open
// on "No event" and the next Save would untie the presentation from it (#1221).
// It is deliberately not named: this viewer may not be allowed to see it.
$tiedToUnlisted = 0;
if ($canWrite === true && $plan['eventID'] !== null) {
    $tiedToUnlisted = (int) $plan['eventID'];
    foreach ($eventChoices as $choice) {
        if ((int) $choice['eventID'] === $tiedToUnlisted) {
            $tiedToUnlisted = 0;
            break;
        }
    }
}

$pageTitle = $isNew === true ? 'New worship presentation' : (string) $plan['name'];
$csrf      = htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8');

// 🚩 Flash (e.g. gap #6 pair/unpair refusals redirected back here).
$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width:880px;">
    <h1 class="h4 mb-3"><i class="fa-solid fa-music me-2 text-primary"></i><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?></h1>

    <?php if ($flashMsg !== ''): ?>
        <div class="alert alert-<?php echo htmlspecialchars($flashType !== '' ? $flashType : 'info', ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <?php if ($canWrite === false): ?>
        <div class="alert alert-info small">Read-only view. To edit this plan, you must be an admin or a coordinator of its bound event.</div>
    <?php endif; ?>

    <?php if ($canWrite === true): ?>
        <form method="post" action="<?php echo htmlspecialchars(Site::url('worship/plan/save'), ENT_QUOTES, 'UTF-8'); ?>" class="mb-4">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="planID" value="<?php echo (int) $plan['planID']; ?>">
            <input type="hidden" name="action" value="save-metadata">
            <div class="row g-2">
                <div class="col-md-6">
                    <label class="form-label small">Plan name <span class="text-danger">*</span></label>
                    <input type="text" name="name" value="<?php echo htmlspecialchars((string) $plan['name'], ENT_QUOTES, 'UTF-8'); ?>" required maxlength="120" class="form-control form-control-sm">
                </div>
                <div class="col-md-4">
                    <label class="form-label small" for="plan-eventID">For which event?<?php echo App::isAdmin() === true ? ' (optional)' : ''; ?></label>
                    <select name="eventID" id="plan-eventID" class="form-select form-select-sm"<?php echo App::isAdmin() === true ? '' : ' required'; ?>>
                        <option value=""><?php echo App::isAdmin() === true ? 'No event (a template)' : 'Choose one of your events'; ?></option>
                        <?php if ($tiedToUnlisted > 0): ?>
                            <option value="<?php echo $tiedToUnlisted; ?>" selected>The event it is already tied to (no longer listed)</option>
                        <?php endif; ?>
                        <?php foreach ($eventChoices as $choice): ?>
                            <option value="<?php echo (int) $choice['eventID']; ?>"<?php echo (int) $choice['eventID'] === (int) ($plan['eventID'] ?? 0) ? ' selected' : ''; ?>><?php echo htmlspecialchars((string) $choice['eventName'] . ' (' . \Portal\Core\I18n::formatClockDateTime((string) $choice['startDateTime'], 'j M Y') . ')', ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <div class="form-check form-switch">
                        <input type="checkbox" id="isActive" name="isActive" value="1" class="form-check-input" <?php echo (int) $plan['isActive'] === 1 ? 'checked' : ''; ?>>
                        <label for="isActive" class="form-check-label small">Active</label>
                    </div>
                </div>
                <div class="col-12">
                    <label class="form-label small">Operator notes (not projected)</label>
                    <textarea name="notes" rows="2" maxlength="1000" class="form-control form-control-sm"><?php echo htmlspecialchars((string) ($plan['notes'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                </div>
                <div class="col-12">
                    <button class="btn btn-primary btn-sm"><i class="fa-solid fa-save me-1"></i>Save plan</button>
                    <a href="<?php echo htmlspecialchars(Site::url('worship/plans'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-link btn-sm">Back to list</a>
                </div>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($isNew !== true && AppRegistry::isEnabled('service-plans') === true): ?>
    <!-- 🎶 Gap #6 bridge — paired run-sheet programme (#442) -->
    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h6"><i class="fa-solid fa-list-check me-1"></i>Run-sheet programme</h2>
            <?php if ($runSheetLink !== null): ?>
                <div class="portal-data-list">
                    <div class="portal-data-row">
                        <div class="portal-data-row-main">
                            <a href="<?php echo htmlspecialchars(Site::url('service-plans/edit'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $runSheetLink['planID']; ?>" class="text-decoration-none fw-semibold">
                                <?php echo htmlspecialchars((string) $runSheetLink['title'], ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                            <span class="badge bg-secondary ms-1"><?php echo htmlspecialchars(\Portal\Core\PlainLabels::value((string) $runSheetLink['status']), ENT_QUOTES, 'UTF-8'); ?></span>
                            <div class="small text-muted mt-1">
                                <?php echo htmlspecialchars(date('l j F Y', strtotime((string) $runSheetLink['serviceDate'])), ENT_QUOTES, 'UTF-8'); ?>
                                &middot; <?php echo (int) $runSheetLink['itemCount']; ?> section<?php echo (int) $runSheetLink['itemCount'] === 1 ? '' : 's'; ?>
                                <?php if (count($runSheetLink['songTitles']) > 0): ?>
                                    &middot; songs: <?php echo htmlspecialchars(implode(', ', $runSheetLink['songTitles']), ENT_QUOTES, 'UTF-8'); ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="portal-data-row-aside">
                            <a href="<?php echo htmlspecialchars(Site::url('service-plans/edit'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $runSheetLink['planID']; ?>" class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-pen me-1"></i>Open</a>
                            <a href="<?php echo htmlspecialchars(Site::url('service-plans/print'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $runSheetLink['planID']; ?>" target="_blank" class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-print me-1"></i>Print</a>
                            <?php if ($canWrite === true): ?>
                                <form method="post" action="<?php echo htmlspecialchars(Site::url('worship/plan/link'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                                    <input type="hidden" name="worshipPlanID" value="<?php echo (int) $plan['planID']; ?>">
                                    <input type="hidden" name="action" value="unpair">
                                    <input type="hidden" name="from" value="worship">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" data-confirm="Unlink this run-sheet from this worship plan?" data-confirm-destructive="true"><i class="fa-solid fa-link-slash me-1"></i>Unlink</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php elseif ($canLinkRunSheet === true): ?>
                <?php if (count($runSheetCandidates) > 0): ?>
                    <form method="post" action="<?php echo htmlspecialchars(Site::url('worship/plan/link'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 align-items-end">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="worshipPlanID" value="<?php echo (int) $plan['planID']; ?>">
                        <input type="hidden" name="action" value="pair">
                        <input type="hidden" name="from" value="worship">
                        <div class="col-md-8">
                            <label class="form-label small">Link an existing run-sheet programme</label>
                            <select name="runPlanID" required class="form-select form-select-sm">
                                <option value="">Choose a plan…</option>
                                <?php foreach ($runSheetCandidates as $c): ?>
                                    <option value="<?php echo (int) $c['planID']; ?>">
                                        <?php echo htmlspecialchars((string) $c['title'], ENT_QUOTES, 'UTF-8'); ?>
                                        (<?php echo htmlspecialchars(date('j M Y', strtotime((string) $c['serviceDate'])), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(\Portal\Core\PlainLabels::value((string) $c['status']), ENT_QUOTES, 'UTF-8'); ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <button type="submit" class="btn btn-primary btn-sm w-100"><i class="fa-solid fa-link me-1"></i>Link</button>
                        </div>
                    </form>
                <?php else: ?>
                    <p class="text-muted small mb-0">No unpaired run-sheet programmes available to link.</p>
                <?php endif; ?>
            <?php else: ?>
                <p class="text-muted small mb-0">No run-sheet programme linked.</p>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($isNew !== true): ?>
        <h2 class="h6 mt-4">Slide items (<?php echo count($items); ?>)</h2>
        <?php if ($canWrite === true && count($items) > 1): ?>
            <p class="small text-muted"><i class="fa-solid fa-arrows-up-down me-1"></i>Drag rows to reorder, or use the arrow buttons. Order saves automatically.</p>
        <?php endif; ?>
        <?php if (count($items) === 0): ?>
            <p class="text-muted small">No slides yet.</p>
        <?php else: ?>
            <div class="portal-data-list mb-3" id="planItemList" data-plan-id="<?php echo (int) $plan['planID']; ?>">
            <?php foreach ($items as $i): ?>
                <div class="portal-data-row" data-item-id="<?php echo (int) $i['itemID']; ?>"<?php if ($canWrite === true): ?> style="cursor: grab;"<?php endif; ?>>
                    <div class="portal-data-row-main">
                        <span class="badge bg-secondary me-1"><?php echo (int) $i['sortOrder']; ?></span>
                        <strong><?php
                            switch ((string) $i['itemType']) {
                                case 'song':
                                    echo '<i class="fa-solid fa-music me-1"></i>' . htmlspecialchars((string) ($i['songTitle'] ?? '(song deleted)'), ENT_QUOTES, 'UTF-8');
                                    break;
                                case 'verse':
                                    echo '<i class="fa-solid fa-book-bible me-1"></i>' . htmlspecialchars((string) ($i['slideTitle'] ?? '(verse)'), ENT_QUOTES, 'UTF-8');
                                    break;
                                default:
                                    echo '<i class="fa-solid fa-align-left me-1"></i>' . htmlspecialchars((string) ($i['slideTitle'] ?? '(text slide)'), ENT_QUOTES, 'UTF-8');
                            }
                        ?></strong>
                        <?php if (!empty($i['slideBody']) && (string) $i['itemType'] !== 'song'): ?>
                            <div class="small text-muted"><?php echo htmlspecialchars(mb_substr((string) $i['slideBody'], 0, 120), ENT_QUOTES, 'UTF-8'); ?><?php echo mb_strlen((string) $i['slideBody']) > 120 ? '…' : ''; ?></div>
                        <?php endif; ?>
                        <?php if ($canWrite === true && !empty($i['slideNotes'])): ?>
                            <div class="small text-warning"><i class="fa-solid fa-eye-slash me-1"></i><?php echo htmlspecialchars((string) $i['slideNotes'], ENT_QUOTES, 'UTF-8'); ?></div>
                        <?php endif; ?>
                    </div>
                    <?php if ($canWrite === true): ?>
                        <div class="portal-data-row-aside">
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('worship/plan/save'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                                <input type="hidden" name="planID" value="<?php echo (int) $plan['planID']; ?>">
                                <input type="hidden" name="action" value="move-up">
                                <input type="hidden" name="itemID" value="<?php echo (int) $i['itemID']; ?>">
                                <button class="btn btn-sm btn-outline-secondary" title="Move up"><i class="fa-solid fa-arrow-up"></i></button>
                            </form>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('worship/plan/save'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                                <input type="hidden" name="planID" value="<?php echo (int) $plan['planID']; ?>">
                                <input type="hidden" name="action" value="move-down">
                                <input type="hidden" name="itemID" value="<?php echo (int) $i['itemID']; ?>">
                                <button class="btn btn-sm btn-outline-secondary" title="Move down"><i class="fa-solid fa-arrow-down"></i></button>
                            </form>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('worship/plan/save'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                                <input type="hidden" name="planID" value="<?php echo (int) $plan['planID']; ?>">
                                <input type="hidden" name="action" value="remove-item">
                                <input type="hidden" name="itemID" value="<?php echo (int) $i['itemID']; ?>">
                                <button class="btn btn-sm btn-outline-danger" title="Remove" data-confirm="Remove this slide?" data-confirm-destructive="true"><i class="fa-solid fa-xmark"></i></button>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($canWrite === true): ?>
            <h2 class="h6 mt-4">Add slide</h2>
            <div class="row g-3">
                <div class="col-md-4">
                    <div class="card h-100">
                        <div class="card-body">
                            <h3 class="h6"><i class="fa-solid fa-music me-1"></i>Song</h3>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('worship/plan/save'), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                                <input type="hidden" name="planID" value="<?php echo (int) $plan['planID']; ?>">
                                <input type="hidden" name="action" value="add-song">
                                <select name="songID" required class="form-select form-select-sm mb-2">
                                    <option value="">Pick a song…</option>
                                    <?php foreach ($songs as $s): ?>
                                        <option value="<?php echo (int) $s['songID']; ?>"><?php echo htmlspecialchars((string) $s['title'], ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="btn btn-primary btn-sm w-100"><i class="fa-solid fa-plus me-1"></i>Add</button>
                            </form>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100">
                        <div class="card-body">
                            <h3 class="h6"><i class="fa-solid fa-align-left me-1"></i>Text slide</h3>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('worship/plan/save'), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                                <input type="hidden" name="planID" value="<?php echo (int) $plan['planID']; ?>">
                                <input type="hidden" name="action" value="add-text">
                                <input type="text" name="slideTitle" maxlength="255" placeholder="Heading (optional)" class="form-control form-control-sm mb-1">
                                <textarea name="slideBody" rows="3" placeholder="Body text" required class="form-control form-control-sm mb-2"></textarea>
                                <button class="btn btn-primary btn-sm w-100"><i class="fa-solid fa-plus me-1"></i>Add</button>
                            </form>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100">
                        <div class="card-body">
                            <h3 class="h6"><i class="fa-solid fa-book-bible me-1"></i>Verse</h3>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('worship/plan/save'), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                                <input type="hidden" name="planID" value="<?php echo (int) $plan['planID']; ?>">
                                <input type="hidden" name="action" value="add-verse">
                                <input type="text" name="slideTitle" maxlength="255" placeholder="Reference (e.g. John 3:16)" required class="form-control form-control-sm mb-1">
                                <textarea name="slideBody" rows="3" placeholder="Passage" required class="form-control form-control-sm mb-2"></textarea>
                                <button class="btn btn-primary btn-sm w-100"><i class="fa-solid fa-plus me-1"></i>Add</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <p class="text-muted small">Save the plan first; you can add slide items once it has an ID.</p>
    <?php endif; ?>
</div>
<?php
// 🔀 SortableJS drag-reorder (#308 Phase 3) — Asset helper supplies the
//    CDN URL + SRI integrity. Degrades gracefully: if the script fails
//    to load, the up/down buttons still work.
if ($isNew !== true && $canWrite === true && count($items) > 1) {
    echo Asset::sortableJs();
    ?>
<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
(function () {
    'use strict';
    if (typeof Sortable === 'undefined') return;
    const list = document.getElementById('planItemList');
    if (!list) return;
    const planID = list.dataset.planId;
    const csrf   = <?php echo json_encode($csrf); ?>;
    // The token the page was drawn with is only the fallback: every accepted
    // post spends it and the answer carries the replacement (#1134), which
    // Portal.rememberCsrf() writes into every carrier. Read at posting time.
    const liveToken = () => ((window.Portal && typeof window.Portal.csrf === 'function' && window.Portal.csrf()) || csrf);
    // One drag in flight at a time: two requests holding one token cannot both succeed.
    let saving = false;
    let again  = false;
    // A small message where a refused save is shown: nothing else on the page says so.
    const note = document.createElement('div');
    note.className = 'alert alert-warning small d-none';
    note.setAttribute('role', 'alert');
    note.textContent = <?php echo json_encode('The new order was not saved. Reload the page and try again.'); ?>;
    list.parentNode.insertBefore(note, list);

    async function save(rows) {
        const body = new URLSearchParams();
        body.append('csrf_token', liveToken());
        body.append('planID', planID);
        rows.forEach(r => body.append('items[]', r.dataset.itemId));
        let saved = false;
        try {
            const res = await fetch('<?php echo Router::urlForScript('worship/plan/reorder'); ?>', { method: 'POST', body: body });
            const j = await res.json();
            if (j && window.Portal && typeof window.Portal.rememberCsrf === 'function') {
                window.Portal.rememberCsrf(j);
            }
            saved = !!(j && j.ok === true);
        } catch (e) { console.error('Reorder error:', e); }
        return saved;
    }

    Sortable.create(list, {
        animation: 150,
        ghostClass: 'bg-light',
        handle: '.portal-data-row-main',
        onEnd: async function () {
            // A drag finished while a save is running: save once more afterwards, with the final order.
            if (saving) { again = true; return; }
            saving = true;
            let saved = true;
            do {
                again = false;
                const rows = list.querySelectorAll('.portal-data-row[data-item-id]');
                saved = await save(rows);
                // Renumber the visible sort numbers ONLY when the server kept the order.
                if (saved) {
                    rows.forEach((r, idx) => {
                        const badge = r.querySelector('.badge.bg-secondary');
                        if (badge) badge.textContent = String(idx + 1);
                    });
                }
            } while (again);
            saving = false;
            note.classList.toggle('d-none', saved);
        }
    });
})();
</script>
    <?php
}
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
