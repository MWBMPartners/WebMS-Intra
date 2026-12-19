<?php
// Path: web/_apps/admin/maintenance/force-new-passwords.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Make everybody choose a new password 🔁 (#582 item 2)
 * -----------------------------------------------------------------------------
 * For after a leak, a lost laptop or a doubt about stored passwords: every
 * account that signs in with a PASSWORD is asked to choose a new one before it
 * can sign in again.
 *
 * HOW IT WORKS (the smallest safe design; the reasons are in Auth.php):
 *   - One statement marks every sign-in row that has a usable password
 *     (`Auth::requireNewPasswordFromEveryone()` is the ONE place that sets the
 *     mark). The mark is `tblLocalAccounts.mustChangePasswordAt`.
 *   - At sign-in, a person who types their CORRECT old password is not let in:
 *     the sign-in page tells them to use "Forgot your password?", which e-mails
 *     a link to their own address (proving they own it) and stores the new
 *     password through `Auth::setPassword()`, which clears the mark in the same
 *     breath. An administrator can also set a person's password on the Users
 *     page, which clears it too.
 *   - It does NOT touch the empty-string "unusable password" marker (#728) and
 *     it does not change any hash, so a restore, a rollback or a mistake costs
 *     nothing: people are simply asked, not locked out for good.
 *
 * WHO IS NOT AFFECTED, said on the page: people who sign in with a passkey,
 * Microsoft or Google only (they have no password row to mark); anybody already
 * signed in (use "Sign everybody out" as well, or the tick-box below); and the
 * administrator who presses the button, whose own password is left alone so
 * they cannot lock themselves out on a portal whose e-mail may be the thing in
 * doubt. Other administrators ARE asked, like everybody else.
 *
 * GUARDS: global administrator; form token; the phrase typed exactly (checked
 * here). Activity line: fixed words and a number, never a name.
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
use Portal\Core\Logger;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false || App::isRootAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}

/** The phrase that must be typed; compared on the server. */
$forcePhrase = 'MAKE EVERYONE CHOOSE A NEW PASSWORD';

$db       = App::db();
$h        = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$flash    = '';
$flashTyp = 'info';
$userId   = (int) ($_SESSION['user_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tokenOk = Auth::verifyCsrf((string) ($_POST['csrf_token'] ?? ''));
    $typed   = trim((string) ($_POST['confirm'] ?? ''));
    $alsoOut = isset($_POST['alsoSignOut']) === true && (string) $_POST['alsoSignOut'] === '1';

    if ($tokenOk === false) {
        $flash    = 'This form had expired or was not sent from this page, so nothing has been changed. Please try again.';
        $flashTyp = 'danger';
    } elseif (hash_equals($forcePhrase, $typed) === false) {
        $flash    = 'To be sure this is not a slip, type ' . $forcePhrase . ' (capital letters) in the box. Nothing has been changed.';
        $flashTyp = 'danger';
    } else {
        $marked = null;
        try {
            $marked = Auth::requireNewPasswordFromEveryone($db, $userId);
        } catch (\Throwable $e) {
            $marked = null;
            Logger::errorPlatform('Maintenance', 'Error', 'FORCE_NEW_PASSWORDS_FAILED', 'Asking everybody for a new password failed', $e->getMessage());
        }
        if ($marked === null) {
            $flash    = 'Nothing was changed: the database upgrade that allows this has not been run, or the database refused the change. Run the upgrade at Admin, Upgrade and try again.';
            $flashTyp = 'danger';
        } else {
            $signedOut = false;
            if ($alsoOut === true) {
                try {
                    $signedOut = Auth::endEverySession($db);
                } catch (\Throwable $e) {
                    $signedOut = false;
                }
            }
            // Fixed words and numbers only (D-137).
            Logger::activity(
                'NewPasswordsRequired',
                'Everybody with a password was asked to choose a new one from the Admin page. Accounts newly asked: ' . $marked
                    . '. Everybody signed out as well: ' . ($signedOut === true ? 'yes' : 'no') . '.',
                $userId
            );
            if ($signedOut === true) {
                // The pressing administrator's own sign-in ended too.
                header('Location: ' . Site::url('login'), true, 302);
                exit();
            }
            $flash    = $marked . ' account(s) will now be asked to choose a new password the next time they sign in with the old one.'
                . ($alsoOut === true ? ' Signing everybody out did NOT work (the database upgrade that allows it has not been run), so people already signed in stay signed in.' : '');
            $flashTyp = $alsoOut === true ? 'warning' : 'success';
        }
    }
}

$counts      = Auth::newPasswordCounts($db);
$pageTitle   = 'Make everybody choose a new password';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Maintenance' => '', 'New passwords for everybody' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf = Auth::csrfToken();
?>
<h1 class="mb-3"><i class="fa-solid fa-key me-2" aria-hidden="true"></i>Make everybody choose a new password</h1>

<?php if ($flash !== ''): ?>
    <div class="alert alert-<?php echo $h($flashTyp); ?>" role="status"><?php echo $h($flash); ?></div>
<?php endif; ?>

<p>Use this after a leak, a lost device or any doubt about stored passwords. Everybody who signs in with a
    <strong>password</strong> must choose a new one before they can sign in again.</p>

<?php if ($counts === null): ?>
    <p class="text-muted">The numbers could not be read (the database upgrade that adds this may not have been run).</p>
<?php else: ?>
    <p><strong><?php echo (int) $counts['withPassword']; ?></strong> account(s) have a password;
        <strong><?php echo (int) $counts['waiting']; ?></strong> of them have not yet chosen a new one.</p>
<?php endif; ?>

<h2 class="h5">What people will see</h2>
<p>Somebody who types their old, correct password is not let in. The sign-in page tells them to use
    "Forgot your password?", which e-mails a link to their own address. Once they have chosen a new password
    they sign in as normal. An administrator can also set a person's password on the Users page.</p>

<h2 class="h5">Who is not affected</h2>
<ul>
    <li>People who sign in with a <strong>passkey, Microsoft or Google</strong> only: they have no password to change.
        (A person with a password <em>and</em> a passkey is asked for the new password only if they use the password.)</li>
    <li>People who are <strong>already signed in</strong>. Tick the box below, or use
        <a href="<?php echo $h(Site::url('admin/maintenance/sign-everyone-out')); ?>">Sign everybody out</a>, to end those.</li>
    <li><strong>Your own password.</strong> It is left alone so you cannot lock yourself out if e-mail is part of the
        problem. Other administrators are asked like everybody else, and need working e-mail to choose a new password
        (or another administrator can set it for them).</li>
</ul>
<p class="small text-muted">Nothing is deleted and no password is changed by this. Passwords people already have still
    exist; they just cannot be used to get in until a new one has been chosen.</p>

<form method="post" class="card card-body mb-4" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
    <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" value="1" id="alsoSignOut" name="alsoSignOut">
        <label class="form-check-label" for="alsoSignOut">Also sign everybody out now (this ends your own sign-in too)</label>
    </div>
    <label for="confirm" class="form-label">Type <code><?php echo $h($forcePhrase); ?></code> to confirm</label>
    <input type="text" class="form-control mb-3" id="confirm" name="confirm" required autocomplete="off">
    <div><button type="submit" class="btn btn-danger">Make everybody choose a new password</button></div>
</form>
<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
