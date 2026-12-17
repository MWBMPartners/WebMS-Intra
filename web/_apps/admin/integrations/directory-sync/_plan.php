<?php
// Path: _apps/admin/integrations/directory-sync/_plan.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Directory sync: what a preview found 📋
 * -----------------------------------------------------------------------------
 * A partial (not an address of its own). `preview.php` includes it with
 * `$syncResult` set to what `DirectorySync::run(... 'preview')` returned. It only
 * SHOWS the plan: nothing here changes anything.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\DirectorySync;
use Portal\Core\DirectorySyncPlan;
use Portal\Core\I18n;

$syncResult = isset($syncResult) === true && is_array($syncResult) === true ? $syncResult : [];
$syncPlan   = $syncResult['plan'] ?? null;
$syncOk     = (string) ($syncResult['outcome'] ?? '') === 'ok' && is_array($syncPlan) === true;

/** @param mixed $value */
$e = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

if ($syncOk === false):
    $reasonWord = (string) ($syncResult['reason'] ?? '');
    $reasonText = DirectorySync::REASONS[$reasonWord] ?? 'The preview could not be completed. Nothing was changed.';
    ?>
    <div class="alert alert-danger" role="alert"><?php echo $e($reasonText); ?></div>
    <?php
    return;
endif;

$counts = is_array($syncPlan['counts'] ?? null) === true ? $syncPlan['counts'] : [];
$byKind = [];
foreach ((array) ($syncPlan['actions'] ?? []) as $action) {
    $byKind[(string) ($action['kind'] ?? '')][] = $action;
}
$blocked = $syncPlan['blocked'] ?? null;

// 👤 One person as one list row: name, then e-mail address underneath.
$personRow = static function (array $action, string $extra = '') use ($e): void {
    $name  = trim((string) ($action['name'] ?? ''));
    $email = (string) ($action['email'] ?? '');
    ?>
    <div class="portal-data-row">
        <div class="portal-data-row-main">
            <strong><?php echo $e($name !== '' ? $name : $email); ?></strong>
            <?php if ($name !== '' && $email !== ''): ?>
                <span class="text-muted small ms-2"><?php echo $e($email); ?></span>
            <?php endif; ?>
            <?php if ($extra !== ''): ?>
                <div class="small text-muted"><?php echo $e($extra); ?></div>
            <?php endif; ?>
        </div>
    </div>
    <?php
};
?>

<div class="alert alert-success" role="status">
    <i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>
    The directory was read and nothing has been changed. This is what a run would do right now.
</div>

<?php if (is_string($blocked) === true && $blocked !== ''): ?>
    <div class="alert alert-warning" role="alert">
        <?php echo $e(DirectorySync::REASONS[$blocked] ?? DirectorySyncPlan::HOLD_WORDS[$blocked] ?? 'A safety stop would apply to this run.'); ?>
        A run would not switch anybody off until you confirm it.
    </div>
<?php endif; ?>

<div class="portal-data-list mb-4">
    <div class="portal-data-row"><div class="portal-data-row-main"><strong><?php echo $e((int) ($counts['create'] ?? 0)); ?></strong> would be created</div></div>
    <div class="portal-data-row"><div class="portal-data-row-main"><strong><?php echo $e((int) ($counts['switch_off'] ?? 0)); ?></strong> would be switched off now</div></div>
    <div class="portal-data-row"><div class="portal-data-row-main"><strong><?php echo $e((int) ($counts['wait'] ?? 0)); ?></strong> would be switched off after the waiting time</div></div>
    <div class="portal-data-row"><div class="portal-data-row-main"><strong><?php echo $e((int) ($counts['switch_on'] ?? 0)); ?></strong> would be switched back on</div></div>
    <div class="portal-data-row"><div class="portal-data-row-main"><strong><?php echo $e((int) ($counts['hold'] ?? 0)); ?></strong> left alone</div></div>
    <div class="portal-data-row"><div class="portal-data-row-main"><strong><?php echo $e((int) ($counts['unchanged'] ?? 0)); ?></strong> already in step, nothing to do</div></div>
</div>

<h2 class="h5">Would be created</h2>
<?php if (count($byKind['create'] ?? []) === 0): ?>
    <p class="text-muted small">Nobody.</p>
<?php else: ?>
    <p class="small text-secondary">These people get an account with no password and no role. They sign in with Microsoft or Google and are matched by e-mail address.</p>
    <div class="portal-data-list mb-4">
        <?php foreach ($byKind['create'] as $action) { $personRow($action); } ?>
    </div>
<?php endif; ?>

<h2 class="h5">Would be switched off</h2>
<?php if (count($byKind['switch_off'] ?? []) === 0 && count($byKind['wait'] ?? []) === 0): ?>
    <p class="text-muted small">Nobody.</p>
<?php else: ?>
    <p class="small text-secondary">Switched off means they can no longer sign in. Nothing is deleted, so they can be brought back without anything being re-entered.</p>
    <div class="portal-data-list mb-4">
        <?php foreach ($byKind['switch_off'] ?? [] as $action) { $personRow($action, 'Switched off now'); } ?>
        <?php foreach ($byKind['wait'] ?? [] as $action) {
            $due = I18n::formatMoment(gmdate('Y-m-d H:i:s', (int) ($action['dueAtUtc'] ?? 0)));
            $personRow($action, 'Left the directory. Would be switched off after waiting, from ' . $due);
        } ?>
    </div>
<?php endif; ?>

<h2 class="h5">Would be switched back on</h2>
<?php if (count($byKind['switch_on'] ?? []) === 0): ?>
    <p class="text-muted small">Nobody.</p>
<?php else: ?>
    <div class="portal-data-list mb-4">
        <?php foreach ($byKind['switch_on'] as $action) { $personRow($action); } ?>
    </div>
<?php endif; ?>

<h2 class="h5">Left alone, and why</h2>
<?php if (count($byKind['hold'] ?? []) === 0): ?>
    <p class="text-muted small">Nobody.</p>
<?php else: ?>
    <div class="portal-data-list mb-4">
        <?php foreach ($byKind['hold'] as $action) {
            $personRow($action, DirectorySyncPlan::HOLD_WORDS[(string) ($action['reason'] ?? '')] ?? 'Left alone');
        } ?>
    </div>
<?php endif; ?>
