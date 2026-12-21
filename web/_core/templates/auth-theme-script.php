<?php
// Path: web/_core/templates/auth-theme-script.php
/**
 * -----------------------------------------------------------------------------
 * The colour-theme script for the standalone sign-in pages (#1263 F2) 🌙
 * -----------------------------------------------------------------------------
 * The sign-in, forgot-password and reset-password pages print their own <head>
 * and do not load portal.js, so they need their own copy of the theme choice.
 * It applies the saved 'light' or 'dark', follows the system for 'auto' (or no
 * choice at all) and the colour-blind-safe palette. This used to be written
 * out in the sign-in page alone; the other two only knew light and dark, so a
 * member on "auto" got a bright page at night.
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
(function(){
    try {
        if (localStorage.getItem('portal-cb') === 'on') { document.documentElement.setAttribute('data-portal-cb', 'on'); }
    } catch (e) { /* storage refused: the ordinary colours */ }
    var t = null;
    try { t = localStorage.getItem('portal-theme'); } catch (e) { /* storage refused */ }
    if (t === 'dark' || t === 'light') {
        document.documentElement.setAttribute('data-bs-theme', t);
    } else if (t === 'auto' || t === null) {
        var prefersDark = window.matchMedia
            && window.matchMedia('(prefers-color-scheme: dark)').matches;
        document.documentElement.setAttribute('data-bs-theme', prefersDark ? 'dark' : 'light');
        if (window.matchMedia) {
            var mq = window.matchMedia('(prefers-color-scheme: dark)');
            if (mq.addEventListener) {
                mq.addEventListener('change', function (e) {
                    document.documentElement.setAttribute('data-bs-theme', e.matches ? 'dark' : 'light');
                });
            }
        }
    }
})();
</script>
