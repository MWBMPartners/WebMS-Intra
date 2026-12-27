<?php
// Path: web/_apps/admin/maintenance/sign-everyone-out.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Sign everybody out 🚪 (#582 item 1)
 * -----------------------------------------------------------------------------
 * Ends EVERY sign-in on the portal at once: every browser, every organisation,
 * and the administrator pressing the button. People simply sign in again.
 *
 * WHY IT EXISTS. Until now the only way to do this was a side effect of the
 * emergency shutdown. An administrator who suspects a borrowed session, or who
 * has just changed something that members must not carry over, needed a button
 * that does this and nothing else.
 *
 * THE RULE IS NOT COPIED. `Auth::endEverySession()` is the one place it is done
 * (every account's sign-in number moves by a fresh random amount, so each
 * browser is ended on its next request; the sign-in page already explains why).
 * Nothing here writes a session or an account.
 *
 * WHAT IT DOES NOT DO, said on the page: it does not stop anybody signing in
 * again straight away, change a password, switch off a passkey or a Microsoft
 * or Google link, or close the portal. For those use the other maintenance
 * pages. Who may use it: a GLOBAL administrator only, because it reaches every
 * organisation.
 *
 * GUARDS: global administrator; POST only; form token; the phrase typed exactly
 * (checked here, never in the browser). The activity line holds fixed words
 * only. A failed attempt (wrong phrase) changes nothing and is not recorded as
 * a sign-out.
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
// Everyone who is not an administrator gets the ordinary refusal, and so does an
// administrator of ONE organisation: this reaches every organisation.
if (App::isAdmin() === false || App::isRootAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}

/** The phrase that must be typed; compared on the server. */
$signOutPhrase = 'SIGN EVERYONE OUT';

$db       = App::db();
$h        = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$flash    = '';
$flashTyp = 'info';
$userId   = (int) ($_SESSION['user_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // The form token is asked ONCE: a good answer replaces the token.
    $tokenOk = Auth::verifyCsrf((string) ($_POST['csrf_token'] ?? ''));
    $typed   = trim((string) ($_POST['confirm'] ?? ''));

    if ($tokenOk === false) {
        $flash    = 'This form had expired or was not sent from this page, so nothing has been changed. Please try again.';
        $flashTyp = 'danger';
    } elseif (hash_equals($signOutPhrase, $typed) === false) {
        $flash    = 'To be sure this is not a slip, type ' . $signOutPhrase . ' (capital letters) in the box. Nobody has been signed out.';
        $flashTyp = 'danger';
    } else {
        $ended = false;
        try {
            $ended = Auth::endEverySession($db);
        } catch (\Throwable $e) {
            $ended = false;
            Logger::errorPlatform('Maintenance', 'Error', 'SIGN_OUT_ALL_FAILED', 'Signing everybody out failed', $e->getMessage());
        }
        if ($ended === true) {
            // Fixed words only (D-137): no name, no address.
            Logger::activity('SignEveryoneOut', 'Every sign-in on the portal was ended from the Admin page.', $userId);
            // This administrator's own session is ended too, on its next request.
            // Send them to the sign-in page now rather than let them find out
            // from a refused click.
            header('Location: ' . Site::url('login'), true, 302);
            exit();
        }
        $flash    = 'Nobody could be signed out: the database upgrade that allows it has not been run. Run it at Admin, Upgrade, then try again.';
        $flashTyp = 'danger';
    }
}

$pageTitle   = 'Sign everybody out';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Maintenance' => '', 'Sign everybody out' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf = Auth::csrfToken();
?>
<h1 class="mb-3"><i class="fa-solid fa-right-from-bracket me-2" aria-hidden="true"></i>Sign everybody out</h1>

<?php if ($flash !== ''): ?>
    <div class="alert alert-<?php echo $h($flashTyp); ?>" role="status"><?php echo $h($flash); ?></div>
<?php endif; ?>

<p>This ends <strong>every sign-in on the portal</strong>, in every organisation. Each person is signed out the next
    time their browser asks the portal for anything, and sees the sign-in page. They sign in again as usual: nothing is lost.
    Anybody using two-step sign-in is asked for their code again, even on a device they had chosen to trust.</p>
<ul>
    <li><strong>It includes you.</strong> Your own sign-in is ended too, so you will be taken to the sign-in page.</li>
    <li>It does not stop anybody signing in again straight away, and it does not change anyone's password,
        passkey or Microsoft or Google link. To make people choose a new password, use
        <a href="<?php echo $h(Site::url('admin/maintenance/force-new-passwords')); ?>">Make everybody choose a new password</a>.</li>
    <li>It does not close the portal. To keep people out, use
        <a href="<?php echo $h(Site::url('admin/maintenance/emergency')); ?>">Emergency shutdown</a>.</li>
</ul>

<form method="post" class="card card-body mb-4" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
    <label for="confirm" class="form-label">Type <code><?php echo $h($signOutPhrase); ?></code> to confirm</label>
    <input type="text" class="form-control mb-3" id="confirm" name="confirm" required autocomplete="off">
    <div><button type="submit" class="btn btn-danger">Sign everybody out</button></div>
</form>
<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
