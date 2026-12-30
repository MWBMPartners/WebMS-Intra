<?php
// Path: _apps/cron/webhook-retry.php
/**
 * -----------------------------------------------------------------------------
 * Cron — Outbound webhook async retry sweep 🪝⏰ (#324 v1.1 follow-up)
 * -----------------------------------------------------------------------------
 * Endpoint expected to be called periodically (e.g. every 5-15 minutes) by
 * an external scheduler. Delegates entirely to
 * `Portal\Core\WebhookDispatcher::retryDue()` (migration 166), which sweeps
 * up to 100 `tblWebhookDeliveries` rows still in `status = 'failed'` with
 * `attemptCount` under the class's `MAX_ATTEMPTS` (6) and whose
 * `nextRetryAt` backoff window has elapsed (or was never set), re-delivers
 * each through the SAME sign+POST+record-result path `emit()` uses, and
 * advances every row to 'delivered', back to 'failed' with a fresh
 * exponential-backoff `nextRetryAt`, or to the terminal 'dead' state.
 *
 * Token gate cloned EXACTLY from `cron/event-reminders.php` / `cron/asset-
 * reminders.php`: authenticates via `?key=<webhooks.cron_token>` (constant-
 * time `hash_equals`), 403s when the stored token is empty — migration 166
 * seeds `webhooks.cron_token` as an EMPTY string, so this endpoint refuses
 * every request until an admin sets a real token at /admin (settings key
 * `webhooks.cron_token`, isSensitive = 1, encrypted at rest).
 *
 * `WebhookDispatcher::retryDue()` NEVER throws (see its own doc) — any
 * cURL/DB failure is caught there and folded into the returned summary, so
 * this endpoint can call it unconditionally and always emit a clean
 * text/plain response.
 *
 * @package   Portal\App\Cron
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/324
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\ScheduledJobs;
use Portal\Core\WebhookDispatcher;

// -----------------------------------------------------------------------------
// 🔑 Token gate (constant-time compare) — mirrors reminders.cron_token /
// assets.cron_token / discipleship.cron_token. An empty stored token
// ALWAYS 403s, so this endpoint is inert until an admin explicitly sets
// webhooks.cron_token. Read via App::settings() (NOT Settings::get()) —
// this app's own settings namespace already reads through App::settings()
// elsewhere in WebhookDispatcher.php, so this endpoint stays consistent
// with that.
// -----------------------------------------------------------------------------
// A list (?key[]=x) counts as no token: turning it into text prints a PHP warning.
$incoming = is_string($_GET['key'] ?? null) === true ? $_GET['key'] : '';
$expected = (string) (App::settings('webhooks.cron_token') ?? '');
if ($expected === '' || hash_equals($expected, $incoming) === false) {
    http_response_code(403);
    exit('Forbidden');
}

// ⏰ The token was accepted, so this really is the scheduler
//    calling. Record that the job began (#775). AFTER the gate
//    on purpose: a request with the wrong token must never be
//    able to make a job that has stopped look alive.
ScheduledJobs::began(App::db(), 'cron/webhook-retry');

header('Content-Type: text/plain; charset=utf-8');

if ((string) (App::settings('webhooks.enabled') ?? 'true') !== 'true') {
    // 💬 The chat alerts queue is not an outgoing webhook and is not switched by `webhooks.enabled`:
    //    a notice waiting for another try is the organisation's own choice. Swept here too, quietly,
    //    so the line printed below and the job's recorded outcome stay exactly what they were.
    \Portal\Core\ChatAlerts::retryDue(App::db());
    echo 'Webhooks disabled';
    // ⏰ A FINISH, because a setting switches webhooks off (#775). This path is the job
    //    doing what it was told, not failing to run, and a start
    //    with no finish would report it as having died part-way
    //    — a job working as configured read as broken, for ever.
    ScheduledJobs::finished(App::db(), 'cron/webhook-retry', ScheduledJobs::OUTCOME_REFUSED);
    exit();
}

// -----------------------------------------------------------------------------
// 🔁 Delegate the entire sweep to WebhookDispatcher::retryDue() — see that
// method's own doc for the full selection/backoff/dead-letter contract.
// -----------------------------------------------------------------------------
$summary = WebhookDispatcher::retryDue();
// 💬 Chat alerts notices waiting for another try are swept by this same job, so there is no second
//    scheduled job to set up. It never throws.
$summary['chatAlerts'] = \Portal\Core\ChatAlerts::retryDue(App::db());
// ⏰ THE WORK IS DONE, so record the finish (#775). A run that
//    began and never reached here leaves `finishedAtUtc` empty,
//    which is how a job dying part-way is told apart from one
//    that is not being called at all.
ScheduledJobs::finished(App::db(), 'cron/webhook-retry');


echo 'OK ' . json_encode($summary);
