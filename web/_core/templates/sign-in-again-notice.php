<?php
// Path: web/_core/templates/sign-in-again-notice.php
/**
 * -----------------------------------------------------------------------------
 * "Sign in again first" notice (D-289)
 * -----------------------------------------------------------------------------
 * Drawn by a sensitive page when the person has not signed in within the last
 * five minutes (`SelfServicePassword::recentlyProvedThemselves()`). It says why
 * and gives the sign-out link, the same pattern as the encryption-key page.
 * The page's handler refuses as well: this notice is a courtesy, not the gate.
 *
 * Optional input: `$signInAgainWhat` — a short phrase for what is blocked
 * (for example "add a passkey"); defaults to "make this change".
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\SelfServicePassword;
use Portal\Core\Site;

$signInAgainWhat = isset($signInAgainWhat) === true && is_string($signInAgainWhat) === true && $signInAgainWhat !== ''
    ? $signInAgainWhat : 'make this change';
?>
<div class="alert alert-warning" role="alert" data-state="needs-fresh-sign-in">
    <?php echo htmlspecialchars(SelfServicePassword::MSG_SENSITIVE_NEEDS_SIGN_IN, ENT_QUOTES, 'UTF-8'); ?>
    You cannot <?php echo htmlspecialchars($signInAgainWhat, ENT_QUOTES, 'UTF-8'); ?> until you have.
    <a href="<?php echo htmlspecialchars(Site::url('logout'), ENT_QUOTES, 'UTF-8'); ?>">Sign out</a>,
    sign in again, then come straight back here within five minutes.
</div>
