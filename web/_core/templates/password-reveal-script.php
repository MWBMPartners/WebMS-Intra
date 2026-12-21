<?php
// Path: web/_core/templates/password-reveal-script.php
/**
 * -----------------------------------------------------------------------------
 * Makes every password-reveal button on the page work (#1263 F5) 👁️
 * -----------------------------------------------------------------------------
 * Require this ONCE per page, after the buttons. It carries the answer's own
 * nonce, so the browser runs it under the portal's script rule (#625).
 * -----------------------------------------------------------------------------
 * @package    Portal\Core
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2025-2026 MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);
?>
<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
(function () {
    'use strict';
    var buttons = document.querySelectorAll('[data-portal-reveal-for]');
    Array.prototype.forEach.call(buttons, function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.getAttribute('data-portal-reveal-for'));
            if (input === null) { return; }
            var showing = input.type === 'text';
            input.type = showing ? 'password' : 'text';
            btn.setAttribute('aria-pressed', showing ? 'false' : 'true');
            btn.setAttribute('aria-label', btn.getAttribute(showing ? 'data-label-show' : 'data-label-hide') || '');
            var icon = btn.querySelector('i');
            if (icon !== null) {
                icon.className = showing ? 'fa-solid fa-eye' : 'fa-solid fa-eye-slash';
            }
        });
    });
})();
</script>
