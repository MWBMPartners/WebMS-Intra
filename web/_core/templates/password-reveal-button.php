<?php
// Path: web/_core/templates/password-reveal-button.php
/**
 * -----------------------------------------------------------------------------
 * The "show password" button beside a password box (#1263 F5) 👁️
 * -----------------------------------------------------------------------------
 * Set `$revealTarget` (the id of the password input) before requiring this
 * file. It prints one small button; password-reveal-script.php, required once
 * on the same page, makes it work. The button says whether the password is
 * showing through aria-pressed and its label, so a screen reader hears it.
 *
 * Without JavaScript the button does nothing and the box stays hidden, which
 * is the safe direction. It never sends the password anywhere.
 * -----------------------------------------------------------------------------
 * @package    Portal\Core
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2025-2026 MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$revealTarget = (string) ($revealTarget ?? '');
?>
<button type="button" class="btn btn-outline-secondary" data-portal-reveal-for="<?php echo htmlspecialchars($revealTarget, ENT_QUOTES, 'UTF-8'); ?>"
        aria-pressed="false" aria-label="<?php echo htmlspecialchars(t('auth.show_password'), ENT_QUOTES, 'UTF-8'); ?>"
        data-label-show="<?php echo htmlspecialchars(t('auth.show_password'), ENT_QUOTES, 'UTF-8'); ?>"
        data-label-hide="<?php echo htmlspecialchars(t('auth.hide_password'), ENT_QUOTES, 'UTF-8'); ?>">
    <i class="fa-solid fa-eye" aria-hidden="true"></i>
</button>
