<?php
// Path: public_html/service-plans/new.php
/**
 * Service Plans — create a new plan + seed default sections.
 *
 * @package   Portal\ServicePlans
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/262
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\Denominations;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
// 🛡️ Only an administrator, or somebody the organisation has given the
// "Edit and publish service plans" permission, may change a service plan.
// Asked before the form token is looked at and before anything is read from
// the request, so a refused request writes nothing and spends nothing.
if (App::isAdmin() === false && App::can(Capabilities::SERVICE_PLANS_EDIT) === false) {
    Router::renderError(403);
    exit();
}

$db     = App::db();
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::verifyCsrf($_POST['csrf_token'] ?? '') === true) {
    $title       = trim((string) ($_POST['title'] ?? ''));
    $serviceDate = (string) ($_POST['serviceDate'] ?? '');
    $template    = (string) ($_POST['template'] ?? 'blank');

    if ($title !== '' && strtotime($serviceDate) !== false) {
        try {
            $db->begin_transaction();
            $stmt = $db->prepare(
                'INSERT INTO tblServicePlan (siteID, title, serviceDate, preparedByID) VALUES (?, ?, ?, ?)'
            );
            if ($stmt === false) {
                throw new \RuntimeException('Prepare failed');
            }
            $stmt->bind_param('issi', $siteId, $title, $serviceDate, $userId);
            $stmt->execute();
            $planId = (int) $stmt->insert_id;
            $stmt->close();

            // Seed default items per the chosen template.
            $defaults = match ($template) {
                'sabbath-service' => [
                    ['greeting',      'Welcome & opening prayer', 5],
                    ['song',          'Opening hymn',             5],
                    ['scripture',     'Scripture reading',        5],
                    ['prayer',        'Pastoral prayer',          10],
                    ['offering',      'Offering',                 5],
                    ['special_music', 'Special music',            5],
                    ['sermon',        'Sermon',                   30],
                    ['song',          'Closing hymn',             5],
                    ['prayer',        'Closing prayer / benediction', 3],
                ],
                'communion-service' => [
                    ['greeting',  'Welcome',           5],
                    ['song',      'Opening hymn',      5],
                    ['scripture', 'Communion reading', 5],
                    ['communion', 'Foot washing',      20],
                    ['communion', 'Bread & cup',       20],
                    ['song',      'Closing hymn',      5],
                    ['prayer',    'Benediction',       3],
                ],
                default => [],
            };
            if (count($defaults) > 0) {
                $insStmt = $db->prepare(
                    'INSERT INTO tblServicePlanItem (planID, sectionType, position, title, durationMin) VALUES (?, ?, ?, ?, ?)'
                );
                if ($insStmt !== false) {
                    foreach ($defaults as $idx => $row) {
                        $pos = $idx + 1;
                        $insStmt->bind_param('isisi', $planId, $row[0], $pos, $row[1], $row[2]);
                        $insStmt->execute();
                    }
                    $insStmt->close();
                }
            }
            $db->commit();
            header('Location: ' . Site::url('service-plans/edit') . '?id=' . $planId);
            exit();
        } catch (\Throwable $e) {
            $db->rollback();
            \Portal\Core\Logger::errorPlatform('ServicePlans', 'Warning', 'NEW', $e->getMessage(), '');
        }
    }
}

// ⛪ What the form starts with. An organisation that has set its day of worship
//    (Admin, Settings, Denomination) gets that day and plain words; one that has
//    set nothing gets exactly what it always had (D-294). The template's stored
//    value stays 'sabbath-service' whatever it is called, so nothing saved changes.
$worshipDay    = Denominations::worshipDay($mysqli, $siteId);
$startDay      = $worshipDay === null ? 'Saturday' : Denominations::dayName($worshipDay);
$titleExample  = $worshipDay === null ? 'e.g. Sabbath Service — 12 July' : 'e.g. ' . $startDay . ' service — 12 July';
$standardLabel = $worshipDay === null ? 'Standard Sabbath service (9 sections)' : 'Standard service (9 sections)';

$pageTitle   = 'New service plan';
$pageSection = 'service-plans';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Service Plans' => Site::url('service-plans'), 'New' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf = Auth::csrfToken();
?>

<h1 class="mb-3"><i class="fa-solid fa-plus me-2"></i>New service plan</h1>

<div class="card">
    <div class="card-body">
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="mb-3">
                <label class="form-label">Title</label>
                <input type="text" name="title" class="form-control" required maxlength="255" placeholder="<?php echo htmlspecialchars($titleExample, ENT_QUOTES, 'UTF-8'); ?>">
            </div>
            <div class="mb-3">
                <label class="form-label">Service date</label>
                <input type="date" name="serviceDate" class="form-control" required value="<?php echo date('Y-m-d', strtotime('next ' . $startDay)); ?>">
            </div>
            <div class="mb-3">
                <label class="form-label">Template</label>
                <select name="template" class="form-select">
                    <option value="blank">Blank — start with no sections</option>
                    <option value="sabbath-service" selected><?php echo htmlspecialchars($standardLabel, ENT_QUOTES, 'UTF-8'); ?></option>
                    <option value="communion-service">Communion service (7 sections)</option>
                </select>
                <div class="form-text">Each template seeds a recommended set of sections; you can edit, reorder, add and remove afterwards.</div>
            </div>
            <button type="submit" class="btn btn-primary">Create plan</button>
            <a href="<?php echo htmlspecialchars(Site::url('service-plans'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">Cancel</a>
        </form>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
