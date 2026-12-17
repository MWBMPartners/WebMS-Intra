<?php
// Path: _apps/cron/directory-sync.php
/**
 * -----------------------------------------------------------------------------
 * Cron — Directory user sync 🔄
 * -----------------------------------------------------------------------------
 * Called once a day by whatever runs the scheduled tasks, with
 * `?key=<directorysync.cron_token>` (constant-time compare; an empty stored
 * token refuses everything, as the other jobs do). For every ACTIVE
 * organisation whose directory sync an administrator has turned on, runs one
 * `DirectorySync::run(…, 'scheduled')`: add the people who joined the
 * directory, switch off (never delete) those who left it. Prints counts only.
 *
 * An organisation that has not turned it on is never read from, and one that
 * has turned it on but never previewed is refused by the run itself. A failed
 * directory read changes nothing. See `DirectorySync`.
 *
 * @package   Portal\App\Cron
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\DirectorySync;
use Portal\Core\ScheduledJobs;
use Portal\Core\Settings;

$incoming = (string) ($_GET['key'] ?? '');
$expected = (string) (Settings::get('directorysync.cron_token', '') ?? '');
if ($expected === '' || hash_equals($expected, $incoming) === false) {
    http_response_code(403);
    exit('Forbidden');
}

// ⏰ Recorded only AFTER the token was accepted (#775).
ScheduledJobs::began(App::db(), 'cron/directory-sync');

header('Content-Type: text/plain; charset=utf-8');
$db = App::db();

$siteIds = [];
$result  = $db->query('SELECT `siteID` FROM `tblSites` WHERE `isActive` = 1');
while (($row = $result->fetch_row()) !== null) {
    $siteIds[] = (int) $row[0];
}

$ran = 0;
$failed = 0;
$refused = 0;
foreach ($siteIds as $siteId) {
    $settings = DirectorySync::settings($db, $siteId);
    if ($settings['enabled'] !== 'true') {
        continue;
    }
    $outcome = DirectorySync::run($db, $siteId, 'scheduled');
    if ($outcome['outcome'] === 'ok') {
        $ran++;
    } elseif ($outcome['outcome'] === 'failed') {
        $failed++;
    } else {
        $refused++;
    }
}

// A run that could not read the directory is a failed job; one that was refused (not previewed, busy) did what it was told.
ScheduledJobs::finished(
    $db,
    'cron/directory-sync',
    $failed > 0 ? ScheduledJobs::OUTCOME_FAILED : ($ran === 0 ? ScheduledJobs::OUTCOME_REFUSED : ScheduledJobs::OUTCOME_OK)
);

echo 'OK ' . json_encode(['organisationsRun' => $ran, 'failed' => $failed, 'refused' => $refused]);
