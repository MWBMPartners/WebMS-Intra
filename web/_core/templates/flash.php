<?php
// Path: web/_core/templates/flash.php
declare(strict_types=1);

/**
 * -----------------------------------------------------------------------------
 * The message a handler left for the next page
 * -----------------------------------------------------------------------------
 * Handlers all over the portal answer a form by writing
 * `$_SESSION['flash_msg']` (and `$_SESSION['flash_type']`) and redirecting.
 * Until December 2026 every page had to print that itself, and many did not:
 * saving an announcement or a directory entry, or being refused one, looked
 * as if nothing had happened, and the words turned up later on whichever page
 * did print them.
 *
 * header.php requires this file straight after the top bar. A page that
 * already reads the message itself does so BEFORE it includes header.php and
 * unsets it, so this finds nothing there and the page keeps its one copy. A
 * page that reads it AFTER the header finds nothing, and this copy is the one
 * shown. Either way it is shown once.
 *
 * A page that must show ONLY its own result sets `$portalLeaveSharedFlash` to
 * true before it includes header.php. Nothing is printed or unset then, so the
 * message is still waiting for the page it was meant for. The event
 * suggestions page does this: a message another page left would read there as
 * the outcome of an approval or a rejection.
 *
 * Pages that draw their own <head> do not come through here. That includes
 * the sign-in page, on purpose: it must not print a message another person
 * left waiting in the same browser (#900).
 *
 * The type decides a CSS class and nothing else, so only the four known words
 * are used; anything else is shown as plain information.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

if (isset($_SESSION['flash_msg']) === true && ($portalLeaveSharedFlash ?? false) !== true) {
    $portalFlashText = is_string($_SESSION['flash_msg']) === true ? trim($_SESSION['flash_msg']) : '';
    $portalFlashType = is_string($_SESSION['flash_type'] ?? null) === true ? $_SESSION['flash_type'] : 'info';
    if ($portalFlashType === 'error') {
        $portalFlashType = 'danger';
    }
    if (in_array($portalFlashType, ['success', 'danger', 'warning', 'info'], true) === false) {
        $portalFlashType = 'info';
    }
    unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
    if ($portalFlashText !== '') {
        echo '<div class="alert alert-' . $portalFlashType . '" data-portal-flash role="'
            . ($portalFlashType === 'danger' ? 'alert' : 'status') . '">'
            . htmlspecialchars($portalFlashText, ENT_QUOTES, 'UTF-8')
            . '</div>' . "\n";
    }
    unset($portalFlashText, $portalFlashType);
}
