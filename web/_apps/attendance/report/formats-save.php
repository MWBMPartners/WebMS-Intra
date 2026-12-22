<?php
// Path: _apps/attendance/report/formats-save.php
/**
 * -----------------------------------------------------------------------------
 * Attendance report formats: every change made from the designer page 💾
 * -----------------------------------------------------------------------------
 * ONE POST address for everything the designer page can do (D-297, package R-5):
 * switch a ready-made or own format on or off, copy one, save, restore an
 * earlier version as the newest, delete, and the plain buttons that move,
 * add or remove a section WITHOUT JavaScript.
 *
 * WHO: the organisation's administrators only. Everybody else, and anybody who
 * is not signed in to this organisation, gets the ordinary "page not found"
 * (the same answer as an address that does not exist, D-106). This is
 * deliberately NOT the totals-viewer test: viewing the figures lets a person USE a
 * format, changing the designs is an administrator's job.
 *
 * HOW A FORMAT IS READ, CHECKED AND SAVED: only through AttendanceReportFormats,
 * which locks the row, refuses a stale version and files the old one. Nothing
 * here writes SQL of its own.
 *
 * THE DRAFT: a button that moves a section, or a save that is refused, must not
 * lose what the person typed. So the typed values are kept in the person's own
 * session (`attendance_format_draft`, one at a time, every text cut to a bounded
 * length first) and the page is shown again from it. Nothing is stored in the
 * database until a save succeeds.
 *
 * ACTIVITY LOG: format numbers and version numbers only, never the name, title,
 * heading or introduction, which a person typed.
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
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
if (Auth::check() === false) {
    Auth::requireLogin();
    return;
}
if (App::isAdmin() === false) {
    Router::renderError(404);
    return;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ' . Site::url('attendance/report/formats'));
    exit();
}

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

/** Back to the designer, with a sentence. `$query` is '' or '?edit=12' / '?new=1'. */
$go = static function (string $message, string $type, string $query = ''): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . Site::url('attendance/report/formats') . $query);
    exit();
};

if (Auth::verifyCsrf((string) ($_POST['csrf_token'] ?? '')) === false) {
    $go('Invalid or expired form token. Please try again.', 'danger');
}

/** A posted whole number, or 0. */
$num = static function (string $key): int {
    $v = $_POST[$key] ?? '';

    return (is_string($v) === true && preg_match('/^[0-9]{1,9}$/', $v) === 1) ? (int) $v : 0;
};
/** A posted text, cut to a bounded length (a little over the limit, so that an over-long one is REFUSED, not shortened). */
$text = static function (mixed $v, int $limit): string {
    return is_string($v) === true ? mb_substr($v, 0, $limit + 50) : '';
};
$action = is_string($_POST['action'] ?? null) === true ? (string) $_POST['action'] : '';
$editQuery = static fn (int $id): string => $id > 0 ? '?edit=' . $id : '?new=1';

// ── ⏻ Switching on and off ───────────────────────────────────────────────────
if ($action === 'toggle-built-in') {
    $key    = is_string($_POST['key'] ?? null) === true ? (string) $_POST['key'] : '';
    $active = ($_POST['active'] ?? '') === '1';
    if (Formats::setBuiltInActive($mysqli, $siteId, $userId, $key, $active) === false) {
        $go('That ready-made format was not found.', 'danger');
    }
    Logger::activity('AttendanceReportFormatSwitched', 'Ready-made format ' . ($active === true ? 'switched on' : 'switched off'));
    $go($active === true ? 'The format is switched on.' : 'The format is switched off.', 'success');
}

if ($action === 'toggle-own') {
    $id     = $num('formatID');
    $active = ($_POST['active'] ?? '') === '1';
    if (Formats::findOwn($mysqli, $siteId, $id) === null) {
        $go('That format was not found.', 'danger');
    }
    Formats::setOwnActive($mysqli, $siteId, $userId, $id, $active);
    Logger::activity('AttendanceReportFormatSwitched', 'Format ' . $id . ($active === true ? ' switched on' : ' switched off'));
    $go($active === true ? 'The format is switched on.' : 'The format is switched off.', 'success');
}

if ($action === 'delete-own') {
    $id = $num('formatID');
    if (($_POST['confirm'] ?? '') !== '1') {
        $go('Tick "Really delete" first. Nothing was deleted.', 'danger');
    }
    if (Formats::findOwn($mysqli, $siteId, $id) === null || Formats::deleteOwn($mysqli, $siteId, $id) === false) {
        $go('That format was not found.', 'danger');
    }
    unset($_SESSION['attendance_format_draft']);
    Logger::activity('AttendanceReportFormatDeleted', 'Format ' . $id . ' deleted');
    $go('The format and its earlier versions were deleted.', 'success');
}

if ($action === 'discard-draft') {
    unset($_SESSION['attendance_format_draft']);
    $go('Your unsaved changes were thrown away.', 'info', $editQuery($num('formatID')));
}

// ── 📑 Copying ───────────────────────────────────────────────────────────────
if ($action === 'copy') {
    $source = null;
    $key    = is_string($_POST['key'] ?? null) === true ? (string) $_POST['key'] : '';
    if ($key !== '') {
        $built = Formats::builtIn()[$key] ?? null;
        if ($built !== null) {
            $source = ['name' => $built['name'], 'definition' => $built['definition']];
        }
    } else {
        $own = Formats::findOwn($mysqli, $siteId, $num('formatID'));
        if ($own !== null && $own['readable'] === true) {
            $source = ['name' => $own['name'], 'definition' => $own['definition']];
        }
    }
    if ($source === null) {
        $go('That format was not found, or could not be read.', 'danger');
    }
    $name   = mb_substr('Copy of ' . $source['name'], 0, Formats::NAME_MAX);
    $result = Formats::saveOwn($mysqli, $siteId, $userId, 0, 0, $name, $source['definition']);
    if ($result['ok'] !== true) {
        $go($result['message'], 'danger');
    }
    Logger::activity('AttendanceReportFormatCreated', 'Format ' . $result['formatID'] . ' copied');
    unset($_SESSION['attendance_format_draft']);
    $go('Copied. Change what you like and press Save.', 'success', '?edit=' . $result['formatID']);
}

// ── ⏪ Using an earlier version again ────────────────────────────────────────
if ($action === 'restore') {
    $id = $num('formatID');
    if (Formats::findOwn($mysqli, $siteId, $id) === null) {
        $go('That format was not found.', 'danger');
    }
    $result = Formats::useVersionAgain($mysqli, $siteId, $userId, $id, $num('expectedVersion'), $num('versionNo'));
    if ($result['ok'] !== true) {
        $go($result['message'], 'danger', '?edit=' . $id);
    }
    unset($_SESSION['attendance_format_draft']);
    Logger::activity('AttendanceReportFormatRestored', 'Format ' . $id . ' restored as version ' . $result['versionNo']);
    $go('The earlier version was saved as the newest version (' . $result['versionNo'] . ').', 'success', '?edit=' . $id);
}

// ── ✍️ The form: save, or a button that only changes the sections ───────────
if ($action === 'edit') {
    $id = $num('formatID');
    if ($id > 0 && Formats::findOwn($mysqli, $siteId, $id) === null) {
        $go('That format was not found.', 'danger');
    }

    // What was typed, kept as text (checked later by the class, never trusted here).
    $sections = [];
    $given    = $_POST['sections'] ?? [];
    if (is_array($given) === true) {
        foreach (array_slice(array_values($given), 0, Formats::MAX_SECTIONS + 1) as $s) {
            $s = is_array($s) === true ? $s : [];
            $sections[] = [
                'type'    => $text($s['type'] ?? '', 40),
                'heading' => $text($s['heading'] ?? '', Formats::HEADING_MAX),
                'chart'   => $text($s['chart'] ?? '', 20),
                'group'   => $text($s['group'] ?? '', 20),
                'split'   => $text($s['split'] ?? '', 20),
                'compare' => $text($s['compare'] ?? '', 20),
            ];
        }
    }
    $name = $text($_POST['formatName'] ?? '', Formats::NAME_MAX);
    $def  = [
        'title'       => $text($_POST['title'] ?? '', Formats::TITLE_MAX),
        'intro'       => $text($_POST['intro'] ?? '', Formats::INTRO_MAX),
        'paper'       => $text($_POST['paper'] ?? '', 20),
        'orientation' => $text($_POST['orientation'] ?? '', 20),
        'logo'        => ($_POST['logo'] ?? '') === '1',
        'dates'       => $text($_POST['dates'] ?? '', 30),
        'sections'    => $sections,
    ];
    $version = $num('expectedVersion');

    $keep = static function (array $problems = [], bool $conflict = false) use (&$name, &$def, &$version, $id, $siteId): void {
        $_SESSION['attendance_format_draft'] = [
            // The organisation it was typed in: a person in two organisations never sees it in the other one.
            'siteID' => $siteId, 'formatID' => $id, 'name' => $name, 'def' => $def, 'version' => $version,
            'problems' => $problems, 'conflict' => $conflict,
        ];
    };

    $op = is_string($_POST['op'] ?? null) === true ? (string) $_POST['op'] : 'save';
    if ($op !== 'save') {
        $n = count($def['sections']);
        if ($op === 'add') {
            if ($n >= Formats::MAX_SECTIONS) {
                $keep(['A report may have at most ' . Formats::MAX_SECTIONS . ' sections.']);
                $go('A report may have at most ' . Formats::MAX_SECTIONS . ' sections.', 'danger', $editQuery($id));
            }
            $def['sections'][] = ['type' => 'chart-time', 'heading' => '', 'chart' => 'bar', 'group' => 'month', 'split' => 'none', 'compare' => 'none'];
        } elseif (preg_match('/^(up|down|remove):([0-9]{1,3})$/', $op, $m) === 1 && (int) $m[2] < $n) {
            $i = (int) $m[2];
            if ($m[1] === 'remove') {
                array_splice($def['sections'], $i, 1);
            } else {
                $j = $m[1] === 'up' ? $i - 1 : $i + 1;
                if ($j >= 0 && $j < $n) {
                    [$def['sections'][$i], $def['sections'][$j]] = [$def['sections'][$j], $def['sections'][$i]];
                }
            }
        }
        $keep();
        $go('Not saved yet: press Save when you are happy with the sections.', 'info', $editQuery($id));
    }

    // Too long is refused, never shortened silently.
    $tooLong = [];
    $limits  = [['The name', (string) ($_POST['formatName'] ?? ''), Formats::NAME_MAX], ['The title', (string) ($_POST['title'] ?? ''), Formats::TITLE_MAX]];
    foreach ($def['sections'] as $i => $s) {
        $limits[] = ['The heading of section ' . ($i + 1), $s['heading'], Formats::HEADING_MAX];
    }
    foreach ($limits as [$what, $value, $max]) {
        if (is_string($value) === true && mb_strlen(trim($value)) > $max) {
            $tooLong[] = $what . ' is longer than ' . $max . ' letters.';
        }
    }
    if (count($tooLong) > 0) {
        $keep($tooLong);
        $go('The format was not saved: ' . $tooLong[0], 'danger', $editQuery($id));
    }

    $result = Formats::saveOwn($mysqli, $siteId, $userId, $id, $version, $name, $def);
    if ($result['ok'] === true) {
        unset($_SESSION['attendance_format_draft']);
        Logger::activity($id === 0 ? 'AttendanceReportFormatCreated' : 'AttendanceReportFormatSaved', 'Format ' . $result['formatID'] . ' saved as version ' . $result['versionNo']);
        $go('Saved as version ' . $result['versionNo'] . '.', 'success', '?edit=' . $result['formatID']);
    }
    if ($result['error'] === 'conflict') {
        // Keep what was typed, and move the base to the stored version so a deliberate second save is possible.
        $stored = Formats::findOwn($mysqli, $siteId, $id);
        $version = $stored === null ? $version : (int) $stored['versionNo'];
        $keep([], true);
        $go($result['message'], 'danger', $editQuery($id));
    }
    if ($result['error'] === 'not-found') {
        $go($result['message'], 'danger');
    }
    $keep($result['problems'] === [] ? [$result['message']] : $result['problems']);
    $go($result['message'], 'danger', $editQuery($id));
}

$go('That was not something this page can do.', 'danger');
