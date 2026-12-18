<?php
// Path: web/_apps/admin/maintenance/emergency.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Emergency shutdown 🚨
 * -----------------------------------------------------------------------------
 * Takes the whole portal offline at once, for a security incident or any other
 * emergency (think of the weeks the PHP flaws of October 2026 were being
 * exploited). It reuses the closing page the upgrade uses, with three
 * differences the owner chose on 17 December 2026:
 *
 *   - It can be switched on TWO ways, and either is enough: this button, or a
 *     file called `.offline` beside the `_core` folder (create it over SFTP or
 *     in the hosting panel; delete it to go back). The file works with no
 *     database and no sign-in, for when the database or an administrator's
 *     account is the thing in doubt.
 *   - Only GLOBAL administrators can still sign in while it is on. Everybody
 *     else, API keys, the public website feeds and every scheduled-job address
 *     get "unavailable". No e-mail and no text message is sent
 *     (Mailer::send(), Sms::send()).
 *   - The button can first take a copy of the database and of the files, and
 *     ends every sign-in (including the pressing administrator's: they sign
 *     in again, which proves who is back).
 *
 * WHAT THE BUTTON CANNOT DO, said on the page too: it cannot stop PHP code
 * that is already running, it does not remove a planted file, and it is not a
 * clean-up. It stops new requests being served, which is what buys time.
 * Switching ON with the file leaves current sign-ins alone (the file cannot
 * write to the database); they are blocked by the shutdown itself, but not
 * ended. Use the button as well if you need them ended.
 *
 * Only the button's own switch is turned off from here. If the file exists the
 * page says so and tells the person to delete it: a person who can only reach
 * the portal must not be able to undo a switch somebody set from the server.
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
use Portal\Core\DbBackup;
use Portal\Core\EmergencyFilesBackup;
use Portal\Core\Logger;
use Portal\Core\Maintenance;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
// Everyone who is not an administrator gets the ordinary refusal; an
// administrator of ONE organisation gets none of this either: it closes every
// organisation, so it is a global administrator's alone.
if (App::isAdmin() === false || App::isUmbrellaAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}

$db       = App::db();
$h        = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$source   = Maintenance::emergencySource();
$results  = [];     // lines of what was done, shown after a shutdown
$flash    = '';
$flashTyp = 'info';
$userId   = (int) ($_SESSION['user_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // The form token is asked ONCE: a good answer replaces the token (see
    // Auth::verifyCsrf()), so asking twice would refuse the second ask.
    $tokenOk = Auth::verifyCsrf((string) ($_POST['csrf_token'] ?? ''));
    $action  = (string) ($_POST['action'] ?? '');

    if ($tokenOk === false) {
        $flash    = 'This form had expired or was not sent from this page, so nothing has been changed. Please try again.';
        $flashTyp = 'danger';
    } elseif ($action === 'shutdown') {
        if (trim((string) ($_POST['confirm'] ?? '')) !== 'SHUT DOWN') {
            $flash    = 'To be sure this is not a slip, type SHUT DOWN (capital letters) in the box. Nothing has been changed.';
            $flashTyp = 'danger';
        } elseif ($source !== Maintenance::EMERGENCY_NONE) {
            $flash    = 'The portal is already offline.';
        } else {
            // 1. Close the door FIRST: speed matters more than the copies.
            if (Maintenance::setEmergency(true) !== true) {
                $flash    = 'The shutdown could not be recorded in the database, so nothing has changed. If you cannot wait, create a file named .offline beside the _core folder on the server.';
                $flashTyp = 'danger';
            } else {
                Logger::activity('EmergencyShutdown', 'The portal was taken offline from the Admin page.', $userId);
                $results[] = ['ok', 'The portal is now offline for everyone except global administrators.'];

                // 2. Copies, if asked. A failure is reported, never hidden, and never reopens the portal.
                if (isset($_POST['backupDatabase']) === true) {
                    try {
                        $snap = (new DbBackup($db))->snapshot('emergency-shutdown');
                        $results[] = ($snap['success'] ?? false) === true
                            ? ['ok', 'A copy of the database was taken (' . (int) $snap['tables'] . ' tables). It is on Admin, Maintenance, Backups.']
                            : ['bad', 'The copy of the database could NOT be taken: ' . (string) ($snap['error'] ?? 'unknown reason') . ' The portal is still offline.'];
                    } catch (\Throwable $e) {
                        $results[] = ['bad', 'The copy of the database could NOT be taken. The portal is still offline. The reason is on Admin, Errors.'];
                        Logger::errorPlatform('Maintenance', 'Error', 'EMERGENCY_DB_BACKUP_FAILED', 'The database copy at an emergency shutdown failed', $e->getMessage());
                    }
                }
                if (isset($_POST['backupFiles']) === true) {
                    $files = EmergencyFilesBackup::create();
                    $results[] = $files['success'] === true
                        ? ['ok', 'A copy of the files was taken: ' . $files['files'] . ' files, ' . number_format($files['bytes'] / 1048576, 1) . ' MB, saved as ' . $files['file'] . ' in the _backups folder on the server. It is not encrypted and leaves out the _auth_keys and _backups folders. It holds uploaded files (receipts, safeguarding documents, member files), so delete it from the server as soon as it has been copied somewhere safe: nothing deletes it for you.']
                        : ['bad', 'The copy of the files could NOT be taken: ' . $files['error'] . ' The portal is still offline.'];
                }

                // 3. Last, end every sign-in. This ends this administrator's too.
                $ended = false;
                try {
                    $ended = Auth::endEverySessionAfterRestore($db);
                } catch (\Throwable $e) {
                    $ended = false;
                }
                $results[] = $ended === true
                    ? ['ok', 'Every sign-in has been ended, yours included. Sign in again as a global administrator to carry on.']
                    : ['bad', 'The sign-ins could not be ended (the database upgrade that allows it may not have been run). Everyone except global administrators is still blocked.'];
                // Fixed words only (D-137): which copies were asked for is turned into plain flags first.
                $askedDb    = isset($_POST['backupDatabase']) === true;
                $askedFiles = isset($_POST['backupFiles']) === true;
                Logger::activity(
                    'EmergencyShutdownDone',
                    'Emergency shutdown finished. Database copy ' . ($askedDb === true ? 'asked' : 'not asked')
                        . ', files copy ' . ($askedFiles === true ? 'asked' : 'not asked') . '.',
                    $userId
                );
                $source = Maintenance::emergencySource();
            }
        }
    } elseif ($action === 'restore') {
        if ($source === Maintenance::EMERGENCY_FILE_ON) {
            $flash    = 'The .offline file is on the server. Delete it over SFTP or in the hosting panel to bring the portal back: a person using the portal cannot undo a switch set from the server.';
            $flashTyp = 'warning';
        } elseif ($source === Maintenance::EMERGENCY_NONE) {
            $flash = 'The portal is not offline.';
        } elseif (Maintenance::setEmergency(false) === true) {
            Logger::activity('EmergencyShutdownEnded', 'The portal was brought back online from the Admin page.', $userId);
            $flash    = 'The portal is back online.';
            $flashTyp = 'success';
            $source   = Maintenance::emergencySource();
        } else {
            $flash    = 'It could not be switched back on. Nothing has changed.';
            $flashTyp = 'danger';
        }
    }
}

$pageTitle   = 'Emergency shutdown';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Maintenance' => '', 'Emergency shutdown' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf = Auth::csrfToken();
?>
<h1 class="mb-3"><i class="fa-solid fa-triangle-exclamation me-2" aria-hidden="true"></i>Emergency shutdown</h1>

<?php if ($flash !== ''): ?>
    <div class="alert alert-<?php echo $h($flashTyp); ?>" role="status"><?php echo $h($flash); ?></div>
<?php endif; ?>

<?php foreach ($results as $line): ?>
    <div class="alert alert-<?php echo $line[0] === 'ok' ? 'success' : 'danger'; ?>" role="status"><?php echo $h($line[1]); ?></div>
<?php endforeach; ?>

<?php if ($source !== Maintenance::EMERGENCY_NONE): ?>
    <div class="alert alert-danger">
        <strong>The portal is OFFLINE.</strong>
        <?php echo $source === Maintenance::EMERGENCY_FILE_ON
            ? 'It was switched off by the <code>.offline</code> file on the server.'
            : 'It was switched off with the button on this page.'; ?>
        Only global administrators can sign in. No e-mail or text is being sent, and API keys, the public website
        and scheduled jobs are answered with "unavailable".
    </div>
    <form method="post" class="mb-4">
        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
        <input type="hidden" name="action" value="restore">
        <?php if ($source === Maintenance::EMERGENCY_FILE_ON): ?>
            <p>To bring the portal back, delete the file named <code>.offline</code> that sits beside the <code>_core</code>
                folder (over SFTP or in the hosting panel). This page cannot do it, on purpose.</p>
        <?php else: ?>
            <button type="submit" class="btn btn-success" data-confirm="Bring the portal back online for everyone? Only do this when you are sure it is safe." >Bring the portal back online</button>
        <?php endif; ?>
    </form>
<?php else: ?>
    <p>Use this when the portal must stop answering <strong>now</strong>: a security incident, a flaw being exploited, or
        anything else where letting people in is the bigger risk. It uses the same "closed" page as an upgrade.</p>
    <ul>
        <li>Everyone is shut out except <strong>global administrators</strong>, who can still sign in.</li>
        <li>API keys, the public website's feeds and every scheduled-job address are answered with "unavailable".</li>
        <li>No e-mail and no text message is sent.</li>
        <li>Every sign-in is ended, yours included. You sign in again afterwards.</li>
    </ul>
    <div class="alert alert-secondary small">
        <strong>It buys time, it does not clean up.</strong> It cannot stop code that is already running, and it does not
        remove anything planted on the server. <strong>Another way to switch it on</strong>, with no database and no
        sign-in, is to create an empty file named <code>.offline</code> beside the <code>_core</code> folder on the server.
        Delete the file to go back. (The file leaves current sign-ins alone; use this button too if you need them ended.)
    </div>
    <form method="post" class="card card-body mb-4" style="max-width:40rem;">
        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
        <input type="hidden" name="action" value="shutdown">
        <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" id="bkDb" name="backupDatabase" value="1" checked>
            <label class="form-check-label" for="bkDb">First take a copy of the database (recommended; may take a minute)</label>
        </div>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="bkFiles" name="backupFiles" value="1">
            <label class="form-check-label" for="bkFiles">Also take a copy of the installation's files (a .zip kept on the server; it leaves out the encryption keys and the backups folder)</label>
        </div>
        <p class="small text-secondary">The portal is closed first, then the copies are made, then sign-ins are ended. If a copy fails the portal stays offline and the page says so.</p>
        <label for="confirmBox" class="form-label">Type <code>SHUT DOWN</code> to confirm</label>
        <input type="text" id="confirmBox" name="confirm" class="form-control mb-3" autocomplete="off" autocapitalize="characters" spellcheck="false">
        <button type="submit" class="btn btn-danger"><i class="fa-solid fa-power-off me-1" aria-hidden="true"></i>Take the portal offline now</button>
    </form>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
