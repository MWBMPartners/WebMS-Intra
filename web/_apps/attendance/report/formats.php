<?php
// Path: _apps/attendance/report/formats.php
/**
 * -----------------------------------------------------------------------------
 * Attendance report formats: the designer 🎨
 * -----------------------------------------------------------------------------
 * Lists the ready-made report formats (which can be switched off, and copied but
 * never edited) and the organisation's own, and lets an administrator define a
 * new one with an ordinary form. THERE IS NO JAVASCRIPT ON THIS PAGE: adding,
 * moving and removing a section are plain buttons that post to
 * `attendance/report/formats/save` and come back (D-297, package R-5).
 *
 * WHO: the organisation's administrators only; everybody else gets the ordinary
 * "page not found". Anybody who may see the attendance totals may USE a format
 * (that is decided where a format is used, not here).
 *
 * Everything about a format is read through AttendanceReportFormats, the ONE
 * place a format is read, checked and saved. What a person typed and has not yet
 * saved (a refused save, or a section button) is kept in their own session and
 * drawn from there, so typing is never lost.
 *
 * "Try it" is not here: the PDF is made by another package.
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
use Portal\Core\Auth;
use Portal\Core\AttendanceReportFormats as Formats;
use Portal\Core\Router;
use Portal\Core\Site;

$pageTitle   = 'Attendance report formats';
$pageSection = 'attendance';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Attendance' => Site::url('attendance'), 'Reports' => Site::url('attendance/report'), 'Formats' => ''];

Auth::ensureSession();
if (Auth::check() === false) {
    Auth::requireLogin();
    return;
}
// Administrators only; everybody else gets the same answer as an address that does not exist.
if (App::isAdmin() === false) {
    Router::renderError(404);
    return;
}

$siteId = Site::id();
$e      = static fn (mixed $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$saveUrl = Site::url('attendance/report/formats/save');
$listUrl = Site::url('attendance/report/formats');
$token   = Auth::csrfToken();

// Words for the lists of choices (the stored words are the keys).
$sectionWords = [
    'cards'            => 'Figures in boxes (cards)',
    'chart-time'       => 'Chart over time',
    'chart-type'       => 'Chart by service type',
    'tree'             => 'Service type list with subtotals',
    'classes'          => 'Classes',
    'age-groups'       => 'Age groups',
    'comparison'       => 'Comparison of two periods',
    'headcount-groups' => 'Headcount groups (can show words typed by people)',
    'headcount-list'   => 'Headcount list (a line for each record)',
];
$chartWords   = ['bar' => 'Bar', 'line' => 'Line', 'area' => 'Area', 'stacked' => 'Stacked bar', 'pie' => 'Pie', 'doughnut' => 'Doughnut'];
$groupWords   = ['month' => 'By month', 'week' => 'By week', 'year' => 'By year'];
$splitWords   = ['none' => 'Not split', 'type' => 'By service type', 'class' => 'By class', 'age' => 'By age group'];
$compareWords = ['none' => 'No comparison', 'previous' => 'Against the period before', 'last-year' => 'Against the same dates last year'];
$datesWords   = [
    'as-asked' => 'The dates chosen when the report is made', 'this-month' => 'This month', 'last-month' => 'Last month',
    'this-year' => 'This year', 'last-year' => 'Last year', 'last-12-months' => 'The last 12 months',
];
$paperWords   = ['A4' => 'A4', 'Letter' => 'Letter'];
$orientWords  = ['portrait' => 'Portrait', 'landscape' => 'Landscape'];

// ── 🔎 Which view: the list, a new format, or one of this organisation's own ─
$editId = null;
$isNew  = false;
if (isset($_GET['edit']) === true) {
    $raw = $_GET['edit'];
    if (is_string($raw) === false || preg_match('/^[0-9]{1,9}$/', $raw) !== 1 || (int) $raw === 0) {
        Router::renderError(404);
        return;
    }
    $editId = (int) $raw;
} elseif (isset($_GET['new']) === true) {
    $isNew = true;
}

$all = Formats::listFor($mysqli, $siteId);
$orgHasClasses = Formats::hasClasses($mysqli, $siteId);

// A mix of ready-made and own; the editor only ever sees an own one of THIS organisation.
$own = null;
if ($editId !== null) {
    $own = Formats::findOwn($mysqli, $siteId, $editId);
    if ($own === null) {
        Router::renderError(404);
        return;
    }
}

$draft = $_SESSION['attendance_format_draft'] ?? null;
if (is_array($draft) === true && ($editId !== null || $isNew === true)) {
    if ((int) ($draft['formatID'] ?? -1) !== ($editId ?? 0) || (int) ($draft['siteID'] ?? -1) !== $siteId) {
        $draft = null;
    }
} else {
    $draft = null;
}

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

/** Draws a select from a list of words, with the stored value chosen. */
$select = static function (string $name, string $id, array $words, string $chosen) use ($e): string {
    $out = '<select class="form-select" name="' . $e($name) . '" id="' . $e($id) . '">';
    foreach ($words as $k => $label) {
        $out .= '<option value="' . $e((string) $k) . '"' . ((string) $k === $chosen ? ' selected' : '') . '>' . $e($label) . '</option>';
    }

    return $out . '</select>';
};

// ═════════════════════════════════════════════════════════════════════════════
if ($editId !== null || $isNew === true):
    // What the form shows: the kept draft, or the stored format, or a blank start.
    $blank = ['title' => '', 'intro' => '', 'paper' => 'A4', 'orientation' => 'portrait', 'logo' => false, 'dates' => 'as-asked',
        'sections' => [['type' => 'chart-time', 'heading' => '', 'chart' => 'bar', 'group' => 'month', 'split' => 'none', 'compare' => 'none']]];
    if ($draft !== null) {
        $name = (string) ($draft['name'] ?? '');
        $def  = is_array($draft['def'] ?? null) === true ? $draft['def'] + $blank : $blank;
        $ver  = (int) ($draft['version'] ?? 0);
    } elseif ($own !== null) {
        $name = (string) $own['name'];
        $def  = $own['readable'] === true ? $own['definition'] + $blank : $blank;
        $ver  = (int) $own['versionNo'];
    } else {
        $name = '';
        $def  = $blank;
        $ver  = 0;
    }
    $sections = is_array($def['sections'] ?? null) === true ? array_values($def['sections']) : [];
    $versions = $editId !== null ? Formats::versions($mysqli, $siteId, $editId) : [];
    $nSections = count($sections);
    ?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h1 class="mb-0"><i class="fa-solid fa-palette me-2"></i><?php echo $editId === null ? 'New report format' : 'Change report format'; ?></h1>
    <a href="<?php echo $e($listUrl); ?>" class="btn btn-outline-secondary"><i class="fa-solid fa-arrow-left me-1"></i> All formats</a>
</div>

    <?php if ($own !== null && $own['readable'] === false && $draft === null): ?>
<div class="alert alert-warning">This format could not be read, so it cannot be used. Fill the form in and save it to replace it.</div>
    <?php endif; ?>
    <?php if ($draft !== null && ($draft['conflict'] ?? false) === true): ?>
<div class="alert alert-warning" role="alert">
    Somebody else saved this format while you were changing it, so your save was refused. The boxes below hold what <strong>you</strong> typed.
    If you save now, your version replaces theirs; theirs stays in the list of earlier versions and can be used again.
</div>
    <?php elseif ($draft !== null): ?>
<div class="alert alert-info" role="status">These are changes you have not saved yet.</div>
    <?php endif; ?>
    <?php if ($draft !== null && is_array($draft['problems'] ?? null) === true && count($draft['problems']) > 0): ?>
<div class="alert alert-danger" role="alert">
    <strong>Not saved:</strong>
    <ul class="mb-0">
        <?php foreach ($draft['problems'] as $p): ?>
        <li><?php echo $e($p); ?></li>
        <?php endforeach; ?>
    </ul>
</div>
    <?php endif; ?>

<form method="post" action="<?php echo $e($saveUrl); ?>" class="card mb-4">
    <input type="hidden" name="csrf_token" value="<?php echo $e($token); ?>">
    <input type="hidden" name="action" value="edit">
    <input type="hidden" name="formatID" value="<?php echo (int) ($editId ?? 0); ?>">
    <input type="hidden" name="expectedVersion" value="<?php echo $ver; ?>">
    <input type="hidden" name="logo" value="<?php echo ($def['logo'] ?? false) === true ? '1' : '0'; ?>">
    <div class="card-body">
        <?php /* Save comes FIRST in the form: pressing Enter in a box presses the first button. */ ?>
        <button type="submit" name="op" value="save" class="btn btn-success mb-3"><i class="fa-solid fa-floppy-disk me-1"></i> Save</button>

        <div class="row g-3">
            <div class="col-12 col-md-6">
                <label for="formatName" class="form-label">Name of the format <span class="text-danger">*</span></label>
                <input type="text" class="form-control" name="formatName" id="formatName" maxlength="<?php echo Formats::NAME_MAX; ?>" value="<?php echo $e($name); ?>">
                <div class="form-text">Shown in the list. Only administrators see it.</div>
            </div>
            <div class="col-12 col-md-6">
                <label for="title" class="form-label">Title printed on the report <span class="text-danger">*</span></label>
                <input type="text" class="form-control" name="title" id="title" maxlength="<?php echo Formats::TITLE_MAX; ?>" value="<?php echo $e($def['title'] ?? ''); ?>">
            </div>
            <div class="col-12">
                <label for="intro" class="form-label">Short introduction <small class="text-muted">(optional, plain text, up to <?php echo Formats::INTRO_MAX; ?> letters)</small></label>
                <textarea class="form-control" name="intro" id="intro" rows="3"><?php echo $e($def['intro'] ?? ''); ?></textarea>
            </div>
            <div class="col-6 col-md-3">
                <label for="paper" class="form-label">Paper</label>
                <?php echo $select('paper', 'paper', $paperWords, (string) ($def['paper'] ?? 'A4')); ?>
            </div>
            <div class="col-6 col-md-3">
                <label for="orientation" class="form-label">Direction</label>
                <?php echo $select('orientation', 'orientation', $orientWords, (string) ($def['orientation'] ?? 'portrait')); ?>
            </div>
            <div class="col-12 col-md-6">
                <label for="dates" class="form-label">Dates the report usually covers</label>
                <?php echo $select('dates', 'dates', $datesWords, (string) ($def['dates'] ?? 'as-asked')); ?>
            </div>
        </div>

        <h2 class="h5 mt-4">Sections <small class="text-muted">(<?php echo $nSections; ?> of <?php echo Formats::MAX_SECTIONS; ?>)</small></h2>
        <p class="text-muted small mb-2">
            Sections are printed from the top down. Use the buttons to move or remove one; nothing is saved until you press Save.
            The report never includes the Notes of a record. A "Headcount groups" section can show words people typed (for example the event name on an anonymous check-in), so leave it out of any report that is sent outside the organisation.
        </p>

        <?php foreach ($sections as $i => $s): ?>
            <?php $s = is_array($s) === true ? $s : []; ?>
        <fieldset class="border rounded p-3 mb-3">
            <legend class="float-none w-auto px-2 fs-6 mb-0">Section <?php echo $i + 1; ?></legend>
            <div class="row g-3">
                <div class="col-12 col-md-5">
                    <label for="s<?php echo $i; ?>type" class="form-label">Kind of section</label>
                    <?php echo $select('sections[' . $i . '][type]', 's' . $i . 'type', $sectionWords, (string) ($s['type'] ?? '')); ?>
                </div>
                <div class="col-12 col-md-7">
                    <label for="s<?php echo $i; ?>heading" class="form-label">Heading</label>
                    <input type="text" class="form-control" name="sections[<?php echo $i; ?>][heading]" id="s<?php echo $i; ?>heading" maxlength="<?php echo Formats::HEADING_MAX; ?>" value="<?php echo $e($s['heading'] ?? ''); ?>">
                </div>
                <div class="col-6 col-md-3">
                    <label for="s<?php echo $i; ?>chart" class="form-label">Chart</label>
                    <?php echo $select('sections[' . $i . '][chart]', 's' . $i . 'chart', $chartWords, (string) ($s['chart'] ?? 'bar')); ?>
                </div>
                <div class="col-6 col-md-3">
                    <label for="s<?php echo $i; ?>group" class="form-label">Grouped</label>
                    <?php echo $select('sections[' . $i . '][group]', 's' . $i . 'group', $groupWords, (string) ($s['group'] ?? 'month')); ?>
                </div>
                <div class="col-6 col-md-3">
                    <label for="s<?php echo $i; ?>split" class="form-label">Split</label>
                    <?php echo $select('sections[' . $i . '][split]', 's' . $i . 'split', $splitWords, (string) ($s['split'] ?? 'none')); ?>
                </div>
                <div class="col-6 col-md-3">
                    <label for="s<?php echo $i; ?>compare" class="form-label">Compare</label>
                    <?php echo $select('sections[' . $i . '][compare]', 's' . $i . 'compare', $compareWords, (string) ($s['compare'] ?? 'none')); ?>
                </div>
            </div>
            <div class="mt-3 d-flex gap-2 flex-wrap">
                <?php if ($i > 0): ?>
                <button type="submit" name="op" value="up:<?php echo $i; ?>" class="btn btn-sm btn-outline-secondary">Move up</button>
                <?php endif; ?>
                <?php if ($i < $nSections - 1): ?>
                <button type="submit" name="op" value="down:<?php echo $i; ?>" class="btn btn-sm btn-outline-secondary">Move down</button>
                <?php endif; ?>
                <button type="submit" name="op" value="remove:<?php echo $i; ?>" class="btn btn-sm btn-outline-danger">Remove this section</button>
            </div>
        </fieldset>
        <?php endforeach; ?>

        <?php if ($nSections === 0): ?>
        <p class="text-muted">A report needs at least one section.</p>
        <?php endif; ?>
        <?php if ($nSections < Formats::MAX_SECTIONS): ?>
        <button type="submit" name="op" value="add" class="btn btn-outline-primary"><i class="fa-solid fa-plus me-1"></i> Add a section</button>
        <?php endif; ?>

        <hr>
        <button type="submit" name="op" value="save" class="btn btn-success"><i class="fa-solid fa-floppy-disk me-1"></i> Save</button>
    </div>
</form>

    <?php if ($draft !== null): ?>
<form method="post" action="<?php echo $e($saveUrl); ?>" class="mb-4">
    <input type="hidden" name="csrf_token" value="<?php echo $e($token); ?>">
    <input type="hidden" name="action" value="discard-draft">
    <input type="hidden" name="formatID" value="<?php echo (int) ($editId ?? 0); ?>">
    <button type="submit" class="btn btn-outline-secondary">Throw away my unsaved changes</button>
</form>
    <?php endif; ?>

    <?php if ($editId !== null): ?>
<h2 class="h5">Earlier versions</h2>
        <?php if (count($versions) === 0): ?>
<p class="text-muted">There are none yet. Each save keeps the version before it (the last <?php echo Formats::MAX_VERSIONS; ?>).</p>
        <?php else: ?>
<p class="text-muted small">Using one saves it as the newest version. Nothing is lost: the version you replace is kept too.</p>
<div class="portal-data-list mb-4">
    <div class="portal-data-row portal-data-header d-none d-md-flex">
        <div class="col-md-2">Version</div>
        <div class="col-md-5">Name</div>
        <div class="col-md-3">Saved</div>
        <div class="col-md-2 text-end">Action</div>
    </div>
            <?php foreach ($versions as $v): ?>
    <div class="portal-data-row">
        <div class="col-12 col-md-2"><span class="d-md-none fw-semibold">Version: </span><?php echo (int) $v['versionNo']; ?></div>
        <div class="col-12 col-md-5"><span class="d-md-none fw-semibold">Name: </span><?php echo $e($v['formatName']); ?></div>
        <div class="col-12 col-md-3"><span class="d-md-none fw-semibold">Saved: </span><?php echo $e($v['createdAt']); ?></div>
        <div class="col-12 col-md-2 text-md-end">
            <form method="post" action="<?php echo $e($saveUrl); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo $e($token); ?>">
                <input type="hidden" name="action" value="restore">
                <input type="hidden" name="formatID" value="<?php echo (int) $editId; ?>">
                <input type="hidden" name="expectedVersion" value="<?php echo (int) ($own['versionNo'] ?? 0); ?>">
                <input type="hidden" name="versionNo" value="<?php echo (int) $v['versionNo']; ?>">
                <button type="submit" class="btn btn-sm btn-outline-primary">Use this version again</button>
            </form>
        </div>
    </div>
            <?php endforeach; ?>
</div>
        <?php endif; ?>
    <?php endif; ?>

    <?php
// ═════════════════════════════════════════════════════════════════════════════
else:
    $builtIn = array_values(array_filter($all, static fn (array $f): bool => $f['kind'] === 'built-in'));
    $mine    = array_values(array_filter($all, static fn (array $f): bool => $f['kind'] === 'own'));
    ?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h1 class="mb-0"><i class="fa-solid fa-palette me-2"></i>Attendance report formats</h1>
    <div class="d-flex gap-2">
        <a href="<?php echo $e(Site::url('attendance/report')); ?>" class="btn btn-outline-secondary"><i class="fa-solid fa-arrow-left me-1"></i> Back to reports</a>
        <a href="<?php echo $e($listUrl . '?new=1'); ?>" class="btn btn-success"><i class="fa-solid fa-plus me-1"></i> New format</a>
    </div>
</div>
<p class="text-muted">
    A format is the design of a downloadable attendance report: its title, paper and sections. Ready-made formats cannot be changed; copy one to start your own.
    Anybody who may see the attendance totals can use a format that is switched on. Notes never appear in a report.
</p>

<h2 class="h5">Ready-made formats</h2>
<div class="portal-data-list mb-4">
    <div class="portal-data-row portal-data-header d-none d-md-flex">
        <div class="col-md-4">Name</div>
        <div class="col-md-3">Status</div>
        <div class="col-md-5 text-end">Actions</div>
    </div>
    <?php foreach ($builtIn as $f): ?>
    <div class="portal-data-row">
        <div class="col-12 col-md-4">
            <span class="d-md-none fw-semibold">Name: </span><strong><?php echo $e($f['name']); ?></strong>
            <?php if ($f['key'] === Formats::AS_ON_SCREEN): ?>
            <div class="small text-muted">The page's own chart type and hidden series, sent in the address. Off until you switch it on.</div>
            <?php elseif ($f['needsClasses'] === true): ?>
            <div class="small text-muted">Offered only where the organisation has classes.</div>
            <?php endif; ?>
        </div>
        <div class="col-12 col-md-3">
            <span class="d-md-none fw-semibold">Status: </span>
            <span class="badge bg-<?php echo $f['isActive'] === true ? 'success' : 'secondary'; ?>"><?php echo $f['isActive'] === true ? 'On' : 'Off'; ?></span>
        </div>
        <div class="col-12 col-md-5 text-md-end d-flex gap-2 justify-content-md-end flex-wrap">
            <?php if ($f['isActive'] === true && ($f['needsClasses'] === false || $orgHasClasses === true)): ?>
            <a class="btn btn-sm btn-outline-secondary" data-try-it href="<?php echo $e(Site::url('attendance/report/pdf') . '?' . http_build_query(['format' => $f['key']])); ?>">Try it</a>
            <?php endif; ?>
            <form method="post" action="<?php echo $e($saveUrl); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo $e($token); ?>">
                <input type="hidden" name="action" value="toggle-built-in">
                <input type="hidden" name="key" value="<?php echo $e($f['key']); ?>">
                <input type="hidden" name="active" value="<?php echo $f['isActive'] === true ? '0' : '1'; ?>">
                <button type="submit" class="btn btn-sm btn-outline-<?php echo $f['isActive'] === true ? 'warning' : 'success'; ?>"><?php echo $f['isActive'] === true ? 'Switch off' : 'Switch on'; ?></button>
            </form>
            <form method="post" action="<?php echo $e($saveUrl); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo $e($token); ?>">
                <input type="hidden" name="action" value="copy">
                <input type="hidden" name="key" value="<?php echo $e($f['key']); ?>">
                <button type="submit" class="btn btn-sm btn-outline-primary">Copy this one</button>
            </form>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<h2 class="h5">Your organisation's own formats</h2>
<div class="portal-data-list mb-4">
    <?php if (count($mine) === 0): ?>
    <div class="portal-data-row"><div class="col-12 text-center text-muted py-3">None yet. Copy a ready-made format, or press "New format".</div></div>
    <?php else: ?>
    <div class="portal-data-row portal-data-header d-none d-md-flex">
        <div class="col-md-4">Name</div>
        <div class="col-md-2">Version</div>
        <div class="col-md-2">Status</div>
        <div class="col-md-4 text-end">Actions</div>
    </div>
        <?php foreach ($mine as $f): ?>
    <div class="portal-data-row">
        <div class="col-12 col-md-4">
            <span class="d-md-none fw-semibold">Name: </span><strong><?php echo $e($f['name']); ?></strong>
            <?php if ($f['readable'] === false): ?>
            <div class="small text-danger">This format could not be read, so it is not used. Open it and save it again to repair it.</div>
            <?php endif; ?>
        </div>
        <div class="col-12 col-md-2"><span class="d-md-none fw-semibold">Version: </span><?php echo (int) $f['versionNo']; ?></div>
        <div class="col-12 col-md-2">
            <span class="d-md-none fw-semibold">Status: </span>
            <span class="badge bg-<?php echo $f['isActive'] === true ? 'success' : 'secondary'; ?>"><?php echo $f['isActive'] === true ? 'On' : 'Off'; ?></span>
        </div>
        <div class="col-12 col-md-4 text-md-end d-flex gap-2 justify-content-md-end flex-wrap">
            <a class="btn btn-sm btn-outline-primary" href="<?php echo $e($listUrl . '?edit=' . (int) $f['formatID']); ?>">Change</a>
            <?php if ($f['isActive'] === true && $f['readable'] === true): ?>
            <a class="btn btn-sm btn-outline-secondary" data-try-it href="<?php echo $e(Site::url('attendance/report/pdf') . '?' . http_build_query(['format' => (string) (int) $f['formatID']])); ?>">Try it</a>
            <?php endif; ?>
            <form method="post" action="<?php echo $e($saveUrl); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo $e($token); ?>">
                <input type="hidden" name="action" value="toggle-own">
                <input type="hidden" name="formatID" value="<?php echo (int) $f['formatID']; ?>">
                <input type="hidden" name="active" value="<?php echo $f['isActive'] === true ? '0' : '1'; ?>">
                <button type="submit" class="btn btn-sm btn-outline-<?php echo $f['isActive'] === true ? 'warning' : 'success'; ?>"><?php echo $f['isActive'] === true ? 'Switch off' : 'Switch on'; ?></button>
            </form>
            <?php if ($f['readable'] === true): ?>
            <form method="post" action="<?php echo $e($saveUrl); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo $e($token); ?>">
                <input type="hidden" name="action" value="copy">
                <input type="hidden" name="formatID" value="<?php echo (int) $f['formatID']; ?>">
                <button type="submit" class="btn btn-sm btn-outline-secondary">Copy</button>
            </form>
            <?php endif; ?>
            <form method="post" action="<?php echo $e($saveUrl); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo $e($token); ?>">
                <input type="hidden" name="action" value="delete-own">
                <input type="hidden" name="formatID" value="<?php echo (int) $f['formatID']; ?>">
                <label class="small me-1"><input type="checkbox" name="confirm" value="1" required> Really delete</label>
                <button type="submit" class="btn btn-sm btn-outline-danger" title="Deletes the format and all its earlier versions">Delete</button>
            </form>
        </div>
    </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
