<?php
// Path: _apps/cron/directory-sync.php
/**
 * -----------------------------------------------------------------------------
 * Cron — Nightly directory sync 🗂️🌙 (D-260)
 * -----------------------------------------------------------------------------
 * Endpoint expected to be called once a night by an external scheduler. It runs
 * the directory sync (Microsoft Entra ID or Google Workspace, whichever each
 * organisation chose) for every organisation that has it in Preview or On and
 * has not switched the nightly run off (Admin, Integrations, Directory sync).
 *
 * All the work, and every safety rule, is in `Portal\Core\DirectorySync`
 * (`runNightly()`); this file is the scheduling shell around it:
 *   - an organisation that is Off, has no row, or has unticked the nightly box
 *     is never visited;
 *   - one that would use details SHARED with the whole installation is refused
 *     (a hand run needs a global administrator; a night-time run has nobody to
 *     ask) and the page says so;
 *   - in mode On a nightly run acts only after a person has run the sync by
 *     hand at least once;
 *   - the cap, the "empty or much smaller read is refused" rule and the
 *     protection of administrators apply unchanged.
 *
 * TOKEN GATE: `?key=` against `directorysync.cron_token`, constant-time
 * `hash_equals()`. An empty stored token ALWAYS answers 403 (migration 461
 * seeds it empty and secret), so the address is inert until a token is made on
 * Admin, Scheduled jobs. Recording that the job ran comes AFTER the gate on
 * purpose, so a wrong token can never make a stopped job look alive (#775).
 *
 * THE OUTPUT is counts only: no name, no address, no organisation's details. It
 * never throws; every organisation's fault is caught inside `runNightly()`.
 *
 * @package   Portal\App\Cron
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\DirectorySync;
use Portal\Core\ScheduledJobs;
use Portal\Core\Settings;

// -----------------------------------------------------------------------------
// 🔑 Token gate (constant-time compare). An empty stored token ALWAYS 403s.
// -----------------------------------------------------------------------------
// A list (?key[]=x) counts as no token: turning it into text prints a PHP warning.
$incoming = is_string($_GET['key'] ?? null) === true ? $_GET['key'] : '';
$expected = (string) (Settings::get('directorysync.cron_token', '') ?? '');
if ($expected === '' || hash_equals($expected, $incoming) === false) {
    http_response_code(403);
    exit('Forbidden');
}

// ⏰ The token was accepted, so this really is the scheduler calling. Record
//    that the job began (#775). AFTER the gate on purpose: a request with the
//    wrong token must never be able to make a job that has stopped look alive.
ScheduledJobs::began(App::db(), 'cron/directory-sync');

header('Content-Type: text/plain; charset=utf-8');

$db      = App::db();
$summary = DirectorySync::runNightly($db);

// ⏰ THE WORK IS DONE, so record the finish (#775). A run that began and never
//    reached here leaves `finishedAtUtc` empty, which is how a job dying part
//    way is told apart from one that is not being called at all. A night with
//    nobody to visit, or only refusals, is still a finish: the job did what it
//    was told. Only a night in which EVERY visited organisation failed is
//    recorded as a failure.
$allFailed = $summary['organisations'] > 0 && $summary['failed'] === $summary['organisations'];
ScheduledJobs::finished($db, 'cron/directory-sync', $allFailed === true ? ScheduledJobs::OUTCOME_FAILED : ScheduledJobs::OUTCOME_OK);

echo "Nightly directory sync - " . $summary['organisations'] . " organisation(s)\n";
echo sprintf("ran=%d refused=%d failed=%d\n", $summary['ran'], $summary['refused'], $summary['failed']);
