<?php
// Path: web/_apps/admin/maintenance/encryption-key.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Encryption key 🔑 (#582 item 3)
 * -----------------------------------------------------------------------------
 * Shows which key the portal is using (a fingerprint only: never the key),
 * how many stored secrets are sealed with it, any retired keys and what still
 * needs them, and the three forms that act (start / finish / delete a retired
 * key), which post to `admin/maintenance/encryption-key/save`.
 *
 * For a GLOBAL administrator only, like Backups: the key protects every
 * organisation's secrets, so no organisation's administrator may change it.
 *
 * Reads only. All the rules are `Portal\Core\KeyRotation`'s.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\KeyRotation;
use Portal\Core\Maintenance;
use Portal\Core\SelfServicePassword;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false || App::isRootAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}

$db        = App::db();
$h         = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$overview  = KeyRotation::overview($db);
$userId    = (int) ($_SESSION['user_id'] ?? 0);
$proved    = SelfServicePassword::recentlyProvedThemselves($userId);
$emergency = Maintenance::emergencySource() !== Maintenance::EMERGENCY_NONE;
$saveUrl   = Site::url('admin/maintenance/encryption-key/save');
$csrf      = Auth::csrfToken();

$pageTitle   = 'Encryption key';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Maintenance' => '', 'Encryption key' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<h1 class="mb-3"><i class="fa-solid fa-lock me-2" aria-hidden="true"></i>Encryption key</h1>

<p>The portal scrambles the secrets it stores (service keys, sign-in tokens, authenticator secrets, queued e-mail) with a key
    kept in a file on the server, <code>enc.key</code> in the <code>_auth_keys</code> folder. Change it when the file may have
    been seen by somebody who should not have, or as a routine precaution. The portal makes the new key itself and never
    shows it.</p>

<?php if ($emergency): ?>
    <div class="alert alert-danger">The portal is in an emergency shutdown. The key cannot be changed until it is back online.</div>
<?php endif; ?>

<div class="card card-body mb-4" data-section="current-key">
    <h2 class="h5">The key in use</h2>
    <?php if ($overview['currentFp'] === null): ?>
        <p class="text-danger mb-0">There is no working key file, so nothing can be read or saved. Put the original <code>enc.key</code> back.</p>
    <?php else: ?>
        <p class="mb-1">Fingerprint: <code><?php echo $h((string) $overview['currentFp']); ?></code>
            (a short label that tells keys apart; it cannot be turned back into the key).</p>
    <?php endif; ?>
    <?php if ($overview['leftoverNewFile']): ?>
        <p class="text-warning mb-1">A leftover file <code>enc.key.new</code> from a change that stopped early is in the folder. The next change removes it.</p>
    <?php endif; ?>
    <?php if ($overview['retiredFileProblem']): ?>
        <p class="text-danger mb-1">The retired keys file exists but cannot be read. Put it right by hand: until then the key cannot be changed.</p>
    <?php endif; ?>
    <?php if ($overview['heldWaiting'] === null || $overview['heldWaiting'] > 0): ?>
        <p class="text-warning mb-0">Rows that a restore could not put back are waiting on the Backup page, so the key cannot be changed until they are put back or cleared.</p>
    <?php endif; ?>
</div>

<div class="card card-body mb-4" data-section="counts">
    <h2 class="h5">What is sealed with it</h2>
    <p class="small text-secondary">Counts of stored values, by which key opens them. "Other" is anything that looks sealed but no key here opens, or a secret stored as plain text.</p>
    <ul class="list-unstyled mb-2">
        <?php foreach ($overview['perTable'] as $table => $row): ?>
            <li><code><?php echo $h($table); ?></code>:
                <?php if ($row['missing']): ?>
                    not in this database yet
                <?php else: ?>
                    <?php echo (int) $row['current']; ?> on the current key,
                    <?php echo (int) $row['retired']; ?> on a retired key,
                    <?php echo (int) $row['other']; ?> other
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if ($overview['stillOnRetired'] > 0): ?>
        <div class="alert alert-warning mb-2" data-state="needs-finish">
            <strong><?php echo (int) $overview['stillOnRetired']; ?> values still use a retired key.</strong>
            They still work. Press Finish to seal them with the current key.
        </div>
        <form method="post" action="<?php echo $h($saveUrl); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
            <input type="hidden" name="action" value="finish">
            <button type="submit" class="btn btn-warning"<?php echo $emergency ? ' disabled' : ''; ?>>Finish: seal them with the current key</button>
        </form>
    <?php endif; ?>
</div>

<?php if ($overview['retired'] !== []): ?>
<div class="card card-body mb-4" data-section="retired-keys">
    <h2 class="h5">Retired keys</h2>
    <p class="small text-secondary">Kept so that backups made before a change can still be opened. Deleting one is for when
        the key may have leaked, and is the step that completes a response to a leak. It cannot be undone.</p>
    <?php foreach ($overview['retired'] as $old): ?>
        <form method="post" action="<?php echo $h($saveUrl); ?>" class="border rounded p-3 mb-2">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="fp" value="<?php echo $h($old['fp']); ?>">
            <input type="hidden" name="acceptCount" value="<?php echo (int) $old['needed']; ?>">
            <p class="mb-2">Fingerprint <code><?php echo $h($old['fp']); ?></code>,
                retired <?php echo $h($old['retiredAtUtc'] !== '' ? $old['retiredAtUtc'] . ' (UTC)' : 'on an unknown date'); ?>.
                <?php echo (int) $old['needed']; ?> stored values still need it.</p>
            <?php if ($old['needed'] > 0): ?>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" name="acceptLoss" value="1" id="accept-<?php echo $h(substr($old['fp'], 0, 8)); ?>">
                    <label class="form-check-label" for="accept-<?php echo $h(substr($old['fp'], 0, 8)); ?>">I accept that <?php echo (int) $old['needed']; ?> stored values become unreadable</label>
                </div>
            <?php endif; ?>
            <label class="form-label" for="del-<?php echo $h(substr($old['fp'], 0, 8)); ?>">Type <code><?php echo $h(KeyRotation::deletePhraseFor($old['fp'])); ?></code> to confirm</label>
            <input type="text" class="form-control mb-2" style="max-width:24rem;" name="confirm" id="del-<?php echo $h(substr($old['fp'], 0, 8)); ?>" autocomplete="off" spellcheck="false">
            <button type="submit" class="btn btn-outline-danger"<?php echo $emergency ? ' disabled' : ''; ?>>Delete this retired key</button>
        </form>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card card-body mb-4" data-section="change">
    <h2 class="h5">Change the key</h2>
    <p>What happens, in order: a backup of the database is taken first (if it cannot be, nothing changes); a new random key is
        made; the current key is saved in the retired keys file; the new key takes its place; every stored secret is sealed
        again with it; remembered home map positions are emptied (they are labelled with the key, so they would no longer match
        a person's erasure request).</p>
    <ul>
        <li><strong>There is no "swap back" button.</strong> The way back is restoring the backup taken first; the retired key
            kept in the key file keeps that backup readable.</li>
        <li>Straight afterwards, take a fresh copy of <strong>both</strong> <code>enc.key</code> and <code>retired-keys.json</code>
            and keep them away from the server.</li>
        <li>The rate-limit labels for network addresses and the stored fingerprints of asset-scan visitors also change; scans
            made before will not be recognised as the same device as scans after.</li>
        <li>If the key <strong>leaked</strong>, changing it is only the start: also delete the retired key afterwards and issue
            every outside secret again (service keys, tokens, webhook addresses), because the old values were readable with the old key.</li>
    </ul>
    <p class="small text-secondary mb-1">This key does <strong>not</strong> protect:</p>
    <ul class="small text-secondary">
        <?php foreach (KeyRotation::NOT_PROTECTED_BY_THIS_KEY as $line): ?>
            <li><?php echo $h($line); ?></li>
        <?php endforeach; ?>
    </ul>
    <?php if ($proved): ?>
        <p class="text-success" data-state="proved">You signed in within the last five minutes, so you can start.</p>
    <?php else: ?>
        <p class="text-warning" data-state="needs-proof">You have not signed in within the last five minutes. <a href="<?php echo $h(Site::url('logout')); ?>">Sign out</a>,
            sign in again, then come straight back here and press the button within five minutes.</p>
    <?php endif; ?>
    <form method="post" action="<?php echo $h($saveUrl); ?>">
        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
        <input type="hidden" name="action" value="start">
        <label class="form-label" for="keyConfirm">Type <code><?php echo $h(KeyRotation::PHRASE); ?></code> to confirm</label>
        <input type="text" class="form-control mb-3" style="max-width:24rem;" name="confirm" id="keyConfirm" autocomplete="off" spellcheck="false">
        <button type="submit" class="btn btn-danger"<?php echo $emergency ? ' disabled' : ''; ?>><i class="fa-solid fa-key me-1" aria-hidden="true"></i>Change the encryption key</button>
        <span class="small text-secondary ms-2">It can take a minute or more. Do not close the page.</span>
    </form>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
