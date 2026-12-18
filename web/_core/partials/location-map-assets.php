<?php
// Path: _core/partials/location-map-assets.php
/**
 * -----------------------------------------------------------------------------
 * Shared partial — Leaflet map assets + init script 🗺️ (#456 Chunk A)
 * -----------------------------------------------------------------------------
 * `portal_location_map_assets(string $cspNonce): void` — emits the pinned
 * Leaflet 1.9.4 CDN tags (with SRI — see DEV_NOTES.md for the verification
 * evidence and the upgrade procedure) plus one nonce'd init script. Include
 * ONCE per map-bearing page, just before `footer.php`.
 *
 * CSP: `script-src`/`style-src` already allow `https://cdn.jsdelivr.net`
 * (header.php's hard-coded policy) — no header.php edit needed. Tiles need
 * the caller to set `$cspImgExtra = 'https://*.tile.openstreetmap.org';`
 * BEFORE requiring header.php (page-scoped widening, #386 precedent).
 *
 * Leaflet's default marker icon resolves relative to the CSS URL (jsdelivr)
 * — NOT covered by `img-src`. Fix: the init script below builds an inline
 * SVG `L.divIcon` marker instead of loading Leaflet's default PNG icons —
 * zero extra CSP surface, no header.php change required.
 *
 * THE TWO ADDRESSES THE SCRIPT ASKS (`geo/lookup`, `geo/w3w-suggest`) are
 * printed by Router::urlForScript() (#536), so a page of one organisation
 * asks that organisation. They were written bare, which under "the first
 * part of the address" asked the DEFAULT organisation, with its settings and
 * its look-up allowance. The explanation is here and not beside the two
 * lines because a comment inside the script would be sent to every browser.
 *
 * THE FORM TOKEN (#1134). Both calls (`geo/lookup`, `geo/w3w-suggest`) SPEND the
 * page's one form token (Auth::verifyCsrf() replaces it on every acceptance,
 * #768) and hand the replacement back as a top-level `csrfToken`. The script
 * therefore (1) reads the token at the moment of posting through
 * Portal.csrf(), which reads every carrier (portal.js loads AFTER this script,
 * so window.Portal is looked at when a button is pressed, never at load);
 * (2) gives EVERY answer, refusals included, to Portal.rememberCsrf(), the one
 * place that writes the meta tag, every csrf_token field and every [data-csrf]
 * element, so the page's Save is not left holding a spent token; and (3) sends
 * ONE request at a time across both calls (`inFlight`), because two requests
 * holding the same token can never both succeed. The explanation is here and
 * not in the script because a comment inside the script goes to every browser.
 *
 * @package   Portal\Core\Partials
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.4.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/456
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Router;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'location-lookup-assets.php';

if (function_exists('portal_location_map_assets') === false) {
    function portal_location_map_assets(string $cspNonce): void
    {
        // 📍 The look-up and suggestion script lives in its own partial now.
        portal_location_lookup_assets($cspNonce);
        $nonce = htmlspecialchars($cspNonce, ENT_QUOTES, 'UTF-8');
        $attribution = htmlspecialchars(t('location.map_attribution'), ENT_QUOTES, 'UTF-8');
        ?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css"
      integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H"
      crossorigin="anonymous">
<script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js"
        integrity="sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH"
        crossorigin="anonymous"></script>
<script nonce="<?php echo $nonce; ?>">
(function () {
    'use strict';

    // 🗺️ Interactive maps — one per .portal-location-map[data-lat] element.
    //    Inline SVG divIcon marker (never Leaflet's default PNG icons) so
    //    img-src needs only the OSM tile host, never jsdelivr.
    function initMaps() {
        if (typeof L === 'undefined') { return; }
        var els = document.querySelectorAll('.portal-location-map[data-lat]');
        els.forEach(function (el) {
            if (el.dataset.portalMapInit === '1') { return; }
            el.dataset.portalMapInit = '1';

            var lat = parseFloat(el.dataset.lat);
            var lng = parseFloat(el.dataset.lng);
            if (isNaN(lat) || isNaN(lng)) { return; }

            var map = L.map(el, { scrollWheelZoom: false }).setView([lat, lng], 15);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '<?php echo $attribution; ?>'
            }).addTo(map);

            if (el.dataset.approx === '1') {
                L.circle([lat, lng], { radius: 150, color: '#0d6efd', fillOpacity: 0.15 }).addTo(map);
            } else {
                var icon = L.divIcon({
                    html: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="32" height="32" fill="#dc3545">'
                        + '<path d="M12 0C7.6 0 4 3.6 4 8c0 5.4 6.8 14.7 7.1 15.1.2.3.6.3.8 0C12.2 22.7 20 13.4 20 8c0-4.4-3.6-8-8-8z"/></svg>',
                    className: 'portal-location-marker',
                    iconSize: [32, 32],
                    iconAnchor: [16, 32],
                    popupAnchor: [0, -30]
                });
                var marker = L.marker([lat, lng], { icon: icon }).addTo(map);
                if (el.dataset.popup) {
                    marker.bindPopup(el.dataset.popup).openPopup();
                }
            }
        });
    }


    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { initMaps(); });
    } else {
        initMaps();
    }
})();
</script>
        <?php
    }
}
