/* =============================================================================
 * WebMS Intra — auto-suggest box for a setting that points at other records
 * =============================================================================
 * Path: web/public_html/assets/js/portal-suggest.js
 *
 * Turns a plain text box into a box that offers real roles, people or venues
 * as you type, and keeps only real ones. It is written for a page that works
 * WITHOUT it: the page draws an ordinary text box (core/templates/suggest-control.php)
 * and this script replaces it on screen. Without JavaScript the box stays
 * plain, and the server still refuses a value that points at nothing.
 *
 * It is a combobox as the ARIA Authoring Practices describe one:
 *   - the typing box has role="combobox", aria-expanded, aria-controls,
 *     aria-autocomplete="list" and aria-activedescendant;
 *   - the suggestions are role="listbox" with role="option" items;
 *   - Down / Up move through them, Enter picks the highlighted one, Escape
 *     closes the list, and a polite live region says how many there are;
 *   - Enter with nothing highlighted never sends the form while there is
 *     typed text (that would save a half-typed answer); Enter in an empty box
 *     does send it, as an ordinary box would;
 *   - chosen items are shown as removable chips (Backspace in an empty box
 *     removes the last one); text left in the box that was never chosen is
 *     thrown away on leaving it, so what is stored is always something that
 *     was picked.
 *
 * The wrapper carries: data-portal-suggest, data-kind (role|person|venue),
 * data-multi ("1" for a list), data-endpoint (the lookup's address) and
 * data-initial (JSON: [{value,label,known}] for what is stored now). The real
 * <input name="..."> inside it keeps holding the value, comma-separated for a
 * list, so the form posts exactly what it always did.
 *
 * Everything shown is put in with textContent, never as HTML. No inline
 * handlers; listeners are added here, so the page's Content Security Policy
 * needs nothing special. The lookup is a read-only GET: no form token is
 * involved, so Portal.csrf() is not touched.
 * ========================================================================== */
(function () {
    'use strict';

    var counter = 0;

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }

    function enhance(root) {
        var store = root.querySelector('input[data-suggest-store]');
        if (!store || root.getAttribute('data-suggest-ready') === '1') { return; }
        root.setAttribute('data-suggest-ready', '1');

        var kind = root.getAttribute('data-kind') || 'role';
        var multi = root.getAttribute('data-multi') === '1';
        var endpoint = root.getAttribute('data-endpoint') || '';
        var items = [];
        try {
            var parsed = JSON.parse(root.getAttribute('data-initial') || '[]');
            if (Array.isArray(parsed)) { items = parsed; }
        } catch (e) { items = []; }

        counter += 1;
        var uid = 'portal-suggest-' + counter;
        var inputId = store.id;
        var invalid = store.className.indexOf('is-invalid') !== -1;

        // The stored value moves to a hidden input; the box people type in
        // takes over the id so the page's own <label for> still points at it.
        store.type = 'hidden';
        store.removeAttribute('id');
        store.removeAttribute('class');

        var wrap = el('div', 'portal-suggest-box form-control d-flex flex-wrap align-items-center gap-1' + (invalid ? ' is-invalid' : ''));
        var chips = el('span', 'portal-suggest-chips');
        var typing = el('input', 'portal-suggest-input border-0 flex-grow-1');
        typing.type = 'text';
        typing.id = inputId;
        typing.autocomplete = 'off';
        typing.setAttribute('role', 'combobox');
        typing.setAttribute('aria-autocomplete', 'list');
        typing.setAttribute('aria-expanded', 'false');
        typing.setAttribute('aria-controls', uid + '-list');
        typing.setAttribute('aria-describedby', uid + '-hint');
        typing.placeholder = kind === 'role' ? 'Start typing a role' : (kind === 'venue' ? 'Start typing a venue' : 'Start typing a name');
        var list = el('ul', 'list-group portal-suggest-list position-absolute w-100 shadow-sm');
        list.id = uid + '-list';
        list.setAttribute('role', 'listbox');
        list.hidden = true;
        var live = el('div', 'visually-hidden');
        live.id = uid + '-hint';
        live.setAttribute('aria-live', 'polite');
        wrap.appendChild(chips);
        wrap.appendChild(typing);
        root.classList.add('position-relative');
        root.appendChild(wrap);
        root.appendChild(list);
        root.appendChild(live);
        // The page writes this hint hidden: it only makes sense once the box works.
        var note = root.nextElementSibling;
        if (note && note.classList.contains('portal-suggest-note')) { note.hidden = false; }

        var options = [];
        var active = -1;
        var timer = null;
        var controller = null;

        function writeStore() {
            var values = items.map(function (it) { return it.value; });
            store.value = multi ? values.join(', ') : (values[0] || '');
        }

        function drawChips() {
            chips.textContent = '';
            items.forEach(function (it, index) {
                var chip = el('span', 'badge d-inline-flex align-items-center gap-1 ' + (it.known === false ? 'text-bg-warning' : 'text-bg-secondary'));
                chip.appendChild(el('span', '', it.label + (it.known === false ? ' (not found)' : '')));
                var remove = el('button', 'btn-close btn-close-white ms-1');
                remove.type = 'button';
                remove.setAttribute('aria-label', 'Remove ' + it.label);
                remove.addEventListener('click', function () {
                    items.splice(index, 1);
                    writeStore();
                    drawChips();
                    typing.focus();
                });
                chip.appendChild(remove);
                chips.appendChild(chip);
            });
            // A single-value box hides its typing field once something is chosen.
            typing.hidden = !multi && items.length > 0;
            if (typing.hidden) { typing.setAttribute('aria-hidden', 'true'); } else { typing.removeAttribute('aria-hidden'); }
        }

        function close() {
            list.hidden = true;
            typing.setAttribute('aria-expanded', 'false');
            typing.removeAttribute('aria-activedescendant');
            active = -1;
        }

        function setActive(index) {
            active = index;
            Array.prototype.forEach.call(list.children, function (li, i) {
                li.setAttribute('aria-selected', i === index ? 'true' : 'false');
                li.classList.toggle('active', i === index);
            });
            if (index >= 0 && list.children[index]) {
                typing.setAttribute('aria-activedescendant', list.children[index].id);
                list.children[index].scrollIntoView({ block: 'nearest' });
            } else {
                typing.removeAttribute('aria-activedescendant');
            }
        }

        function choose(option) {
            var already = items.some(function (it) { return String(it.value).toLowerCase() === String(option.value).toLowerCase(); });
            if (!already) {
                if (!multi) { items = []; }
                items.push({ value: option.value, label: option.label, known: true });
            }
            writeStore();
            drawChips();
            typing.value = '';
            close();
            live.textContent = option.label + ' chosen.';
            if (!typing.hidden) { typing.focus(); }
        }

        function show(results) {
            list.textContent = '';
            options = results.filter(function (r) {
                return !items.some(function (it) { return String(it.value).toLowerCase() === String(r.value).toLowerCase(); });
            });
            options.forEach(function (option, i) {
                var li = el('li', 'list-group-item list-group-item-action', option.label);
                li.id = uid + '-opt-' + i;
                li.setAttribute('role', 'option');
                li.setAttribute('aria-selected', 'false');
                // mousedown, not click: the box must keep focus or blur discards the typing first.
                li.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                    choose(option);
                });
                list.appendChild(li);
            });
            if (options.length === 0) {
                list.hidden = true;
                typing.setAttribute('aria-expanded', 'false');
                live.textContent = typing.value.trim() === '' ? '' : 'No matches.';
                return;
            }
            list.hidden = false;
            typing.setAttribute('aria-expanded', 'true');
            setActive(-1);
            live.textContent = options.length + (options.length === 1 ? ' suggestion' : ' suggestions') + ' available. Use the up and down arrow keys, then Enter.';
        }

        function look() {
            if (controller) { controller.abort(); }
            if (typeof fetch !== 'function' || endpoint === '') { return; }
            controller = typeof AbortController === 'function' ? new AbortController() : null;
            var url = endpoint + (endpoint.indexOf('?') === -1 ? '?' : '&')
                + 'kind=' + encodeURIComponent(kind) + '&q=' + encodeURIComponent(typing.value.trim());
            fetch(url, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
                signal: controller ? controller.signal : undefined
            }).then(function (response) {
                return response.ok ? response.json() : null;
            }).then(function (body) {
                if (body && body.data && Array.isArray(body.data.results)) {
                    show(body.data.results);
                } else if (body === null) {
                    live.textContent = 'Suggestions are not available right now.';
                }
            }).catch(function () { /* aborted or offline: leave the list as it was */ });
        }

        typing.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(look, 180);
        });
        typing.addEventListener('focus', function () {
            if (typing.value.trim() === '' && kind !== 'person') { look(); }
        });
        typing.addEventListener('keydown', function (event) {
            var open = !list.hidden;
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                if (!open) { look(); return; }
                setActive(Math.min(options.length - 1, active + 1));
            } else if (event.key === 'ArrowUp') {
                if (open) { event.preventDefault(); setActive(Math.max(0, active - 1)); }
            } else if (event.key === 'Enter') {
                if (open && active >= 0 && options[active]) {
                    event.preventDefault();
                    choose(options[active]);
                } else if (typing.value.trim() !== '') {
                    // Never send the form with half-typed text in the box.
                    event.preventDefault();
                    if (options.length === 1) { choose(options[0]); }
                }
            } else if (event.key === 'Escape') {
                if (open) { event.preventDefault(); close(); }
            } else if (event.key === 'Backspace' && typing.value === '' && multi && items.length > 0) {
                items.pop();
                writeStore();
                drawChips();
            }
        });
        typing.addEventListener('blur', function () {
            window.clearTimeout(timer);
            close();
            // Only a picked item is kept: unpicked typing is dropped.
            typing.value = '';
        });

        // The stored value is already in the hidden input; it is not rewritten
        // until somebody picks or removes something, so a failed read of
        // data-initial can never wipe it.
        drawChips();
    }

    function start() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-portal-suggest]'), enhance);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
