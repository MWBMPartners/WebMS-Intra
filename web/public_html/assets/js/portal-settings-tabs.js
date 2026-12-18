/* =============================================================================
 * WebMS Intra — tabs on the Advanced settings view
 * =============================================================================
 * Path: web/public_html/assets/js/portal-settings-tabs.js
 *
 * The page writes EVERY group of settings, each marked data-tab="<tab>", and a
 * row of tab links that is written hidden. Here the links are shown and only
 * the groups of the chosen tab are left on screen. With no JavaScript the row
 * of tabs stays hidden and every group is on the page, one after another.
 *
 *   - ?tab=<name> in the address chooses the tab, so one can be linked to; it
 *     is kept up to date as tabs are pressed (history, so Back works).
 *   - While anything is typed in the search box, every tab's groups are shown,
 *     because a search that missed three quarters of the settings would
 *     mislead. Emptying the box brings the tabs back.
 *   - Left and Right arrow keys move between tabs, as on any tab row.
 *
 * Presentation only: nothing here touches a value, a form or a save.
 * ========================================================================== */
(function () {
    'use strict';

    var nav = document.getElementById('settingsTabs');
    var accordion = document.getElementById('settingsAccordion');
    if (!nav || !accordion) { return; }
    var search = document.getElementById('settingsSearch');
    var links = Array.prototype.slice.call(nav.querySelectorAll('a[data-tab]'));

    function names() {
        return links.map(function (a) { return a.getAttribute('data-tab'); });
    }

    function select(tab, push) {
        if (names().indexOf(tab) === -1) { tab = names()[0]; }
        links.forEach(function (a) {
            var on = a.getAttribute('data-tab') === tab;
            a.classList.toggle('active', on);
            a.setAttribute('aria-selected', on ? 'true' : 'false');
            a.tabIndex = on ? 0 : -1;
        });
        Array.prototype.forEach.call(accordion.querySelectorAll('.portal-settings-group[data-tab]'), function (group) {
            if (group.getAttribute('data-tab') === tab) {
                group.setAttribute('data-tab-active', '1');
            } else {
                group.removeAttribute('data-tab-active');
            }
        });
        if (push) {
            var url = new URL(window.location.href);
            url.searchParams.set('topic', 'advanced');
            url.searchParams.set('tab', tab);
            window.history.pushState({ tab: tab }, '', url.toString());
        }
    }

    function searching() {
        return !!search && search.value.trim() !== '';
    }

    function applyMode() {
        accordion.classList.toggle('portal-settings-tabs-on', !searching());
    }

    links.forEach(function (a, index) {
        a.addEventListener('click', function (event) {
            event.preventDefault();
            select(a.getAttribute('data-tab'), true);
        });
        a.addEventListener('keydown', function (event) {
            var step = event.key === 'ArrowRight' ? 1 : (event.key === 'ArrowLeft' ? -1 : 0);
            if (step === 0) { return; }
            event.preventDefault();
            var next = links[(index + step + links.length) % links.length];
            select(next.getAttribute('data-tab'), true);
            next.focus();
        });
    });
    window.addEventListener('popstate', function () {
        select(new URLSearchParams(window.location.search).get('tab') || accordion.getAttribute('data-active-tab') || '', false);
    });
    if (search) { search.addEventListener('input', applyMode); }

    nav.hidden = false;
    select(new URLSearchParams(window.location.search).get('tab') || accordion.getAttribute('data-active-tab') || '', false);
    applyMode();
})();
