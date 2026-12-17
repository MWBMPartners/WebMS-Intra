<?php
// Path: _core/partials/location-lookup-assets.php
/**
 * -----------------------------------------------------------------------------
 * Shared partial -- the address look-up and suggestion script 📍💡
 * -----------------------------------------------------------------------------
 * `portal_location_lookup_assets(string $cspNonce): void` prints the one inline
 * script behind (1) the "Look up coordinates" button, (2) what3words
 * suggestions and (3) address suggestions while typing (Geocoder::suggestEnabled).
 * It was part of `location-map-assets.php`, which also loads the map library
 * from an outside host; it is split out (17 December 2026) so a form that only
 * needs the look-up can load this and contact nobody. `portal_location_map_assets()`
 * calls this too, so a page with a map still gets it, and a static flag makes
 * the script print ONCE per page whichever is called.
 *
 * The addresses it asks are printed by Router::urlForScript() (#536). The form
 * token rules (#1134, #768) are unchanged: the token is read at the moment of
 * posting, every answer goes to Portal.rememberCsrf(), and ONE request is in
 * flight at a time across all three calls. Comments stay out of the script
 * because a comment inside it goes to every browser.
 *
 * @package   Portal\Core\Partials
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Router;

if (function_exists('portal_location_lookup_assets') === false) {
    function portal_location_lookup_assets(string $cspNonce): void
    {
        static $printed = false;
        if ($printed === true) {
            return;
        }
        $printed = true;
        $nonce = htmlspecialchars($cspNonce, ENT_QUOTES, 'UTF-8');
        ?>
<script nonce="<?php echo $nonce; ?>">
(function () {
    'use strict';

    function csrfToken() {
        if (window.Portal && typeof window.Portal.csrf === 'function') {
            var live = window.Portal.csrf();
            if (live) { return live; }
        }
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    // One request at a time across the look-up and the suggestions. The body is
    // built INSIDE the queued step so the token is read when it is posted.
    var inFlight = Promise.resolve();
    function post(address, buildBody) {
        var run = inFlight.then(function () {
            var body = buildBody();
            body.set('csrf_token', csrfToken());
            return fetch(address, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                body: body.toString()
            }).then(function (r) { return r.json(); }).then(function (data) {
                if (window.Portal && typeof window.Portal.rememberCsrf === 'function') {
                    window.Portal.rememberCsrf(data);
                }
                return data;
            });
        });
        inFlight = run.catch(function () { /* keep the queue moving */ });
        return run;
    }

    //    lat/lng inputs named by the button's own data-*-target attrs.
    function bindLookupButtons() {
        document.querySelectorAll('.portal-geo-lookup[data-geo-lookup]').forEach(function (btn) {
            if (btn.dataset.portalLookupBound === '1') { return; }
            btn.dataset.portalLookupBound = '1';
            btn.addEventListener('click', function () {
                var form = btn.closest('form');
                if (!form) { return; }
                var statusEl = btn.parentElement ? btn.parentElement.querySelector('.portal-geo-lookup-status') : null;
                var get = function (attr) {
                    var fieldName = btn.dataset[attr];
                    if (!fieldName) { return ''; }
                    var input = form.querySelector('[name="' + fieldName + '"]');
                    return input ? input.value : '';
                };
                var w3wVal = get('w3wField');
                var addressVal;
                if (btn.dataset.addressFreetext) {
                    addressVal = get('addressFreetext');
                } else {
                    addressVal = [get('addressLine1'), get('addressLine2'), get('addressCity'), get('addressRegion'), get('addressPostcode')]
                        .filter(function (v) { return v !== ''; }).join(', ');
                }
                // 🏠 D-183: a home or a public place, as the form says. A named
                //    checkbox ticked ("not anybody's home") makes it public.
                var kind = btn.dataset.addressKind === 'public' ? 'public' : 'home';
                if (btn.dataset.addressKindPublicField) {
                    // A ticked checkbox (small groups' "not anybody's home",
                    // value 1) or the chosen radio of a home/public pair (the
                    // event form, value 'public').
                    var mark = form.querySelector('[name="' + btn.dataset.addressKindPublicField + '"]:checked');
                    if (mark && (mark.value === '1' || mark.value === 'public')) { kind = 'public'; }
                }
                var countryVal = get('addressCountry');

                btn.disabled = true;
                if (statusEl) { statusEl.textContent = '…'; }

                post('<?php echo Router::urlForScript('geo/lookup'); ?>', function () {
                    var body = new URLSearchParams();
                    if (w3wVal) { body.set('w3w', w3wVal); }
                    body.set('addressKind', kind);
                    if (addressVal) { body.set('address', addressVal); }
                    if (countryVal) { body.set('countryCode', countryVal); }
                    return body;
                }).then(function (data) {
                    btn.disabled = false;
                    if (data && data.ok === true) {
                        var latInput = form.querySelector('[name="' + btn.dataset.latTarget + '"]');
                        var lngInput = form.querySelector('[name="' + btn.dataset.lngTarget + '"]');
                        if (latInput) { latInput.value = data.lat; }
                        if (lngInput) { lngInput.value = data.lng; }
                        if (statusEl) { statusEl.textContent = data.source ? '✓ ' + data.source : '✓'; }
                    } else if (statusEl) {
                        statusEl.textContent = <?php echo json_encode(t('location.lookup_failed'), JSON_UNESCAPED_SLASHES); ?>;
                    }
                }).catch(function () {
                    btn.disabled = false;
                    if (statusEl) { statusEl.textContent = <?php echo json_encode(t('location.lookup_failed'), JSON_UNESCAPED_SLASHES); ?>; }
                });
            });
        });
    }

    // 🔤 W3W autosuggest — debounced 400ms fetch to /geo/w3w-suggest,
    //    populates the input's sibling <datalist>. Degrades silently
    //    (plain text input) when the API isn't configured — the endpoint
    //    replies {ok:false,reason:'disabled'} and this just does nothing.
    function bindW3wSuggest() {
        document.querySelectorAll('input[data-w3w-suggest]').forEach(function (input) {
            if (input.dataset.portalSuggestBound === '1') { return; }
            input.dataset.portalSuggestBound = '1';
            var timer = null;
            input.addEventListener('input', function () {
                clearTimeout(timer);
                var q = input.value;
                if (q.length < 3) { return; }
                timer = setTimeout(function () {
                    post('<?php echo Router::urlForScript('geo/w3w-suggest'); ?>', function () {
                        var body = new URLSearchParams();
                        body.set('q', q);
                        return body;
                    }).then(function (data) {
                        var list = input.getAttribute('list');
                        var datalist = list ? document.getElementById(list) : null;
                        if (!datalist || !data || data.ok !== true) { return; }
                        datalist.innerHTML = '';
                        (data.suggestions || []).forEach(function (s) {
                            var opt = document.createElement('option');
                            opt.value = s.words;
                            opt.label = s.nearestPlace + (s.country ? ', ' + s.country : '');
                            datalist.appendChild(opt);
                        });
                    }).catch(function () { /* best-effort — silent */ });
                }, 400);
            });
        });
    }

    // 💡 Address suggestions — debounced fetch to /geo/suggest for the first
    //    address line (only drawn while a global administrator has switched it
    //    on). Choosing a suggestion fills the other address boxes and the
    //    position. Text only: an option's value is plain text, never markup.
    function bindAddressSuggest() {
        document.querySelectorAll('input[data-address-suggest]').forEach(function (input) {
            if (input.dataset.portalSuggestBound === '1') { return; }
            input.dataset.portalSuggestBound = '1';
            var form = input.closest('form');
            var datalist = document.getElementById(input.getAttribute('list'));
            if (!form || !datalist) { return; }
            var found = {};
            var timer = null;
            var field = function (attr) {
                var n = input.dataset[attr];
                return n ? form.querySelector('[name="' + n + '"]') : null;
            };
            input.addEventListener('input', function () {
                clearTimeout(timer);
                var q = input.value;
                if (found[q]) { return; }
                if (q.length < 4) { return; }
                timer = setTimeout(function () {
                    var country = field('sCountry');
                    post('<?php echo Router::urlForScript('geo/suggest'); ?>', function () {
                        var body = new URLSearchParams();
                        body.set('q', q);
                        if (country && country.value) { body.set('countryCode', country.value); }
                        return body;
                    }).then(function (data) {
                        if (!data || data.ok !== true) { return; }
                        datalist.innerHTML = '';
                        found = {};
                        (data.suggestions || []).forEach(function (s) {
                            var opt = document.createElement('option');
                            opt.value = s.label;
                            found[s.label] = s;
                            datalist.appendChild(opt);
                        });
                    }).catch(function () { /* best-effort: silent */ });
                }, 450);
            });
            // Picking an option sets the box to the whole label, which is
            // recognised here and swapped for the street line plus the rest.
            input.addEventListener('change', function () {
                var s = found[input.value];
                if (!s) { return; }
                input.value = s.line1 || input.value;
                [['sCity', s.city], ['sRegion', s.region], ['sPostcode', s.postcode], ['sCountry', s.countryCode],
                 ['sLat', s.lat], ['sLng', s.lng]].forEach(function (pair) {
                    var el = field(pair[0]);
                    if (el && pair[1] !== '' && pair[1] !== null && pair[1] !== undefined) { el.value = pair[1]; }
                });
                found = {};
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { bindLookupButtons(); bindW3wSuggest(); bindAddressSuggest(); });
    } else {
        bindLookupButtons(); bindW3wSuggest(); bindAddressSuggest();
    }
})();
</script>
        <?php
    }
}
