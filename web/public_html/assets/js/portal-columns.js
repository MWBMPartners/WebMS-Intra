/* =============================================================================
 * WebMS Intra — column widths a person can change (#1300, D-309)
 * =============================================================================
 * Path: web/public_html/assets/js/portal-columns.js
 *
 * Every list with a heading row (`.portal-data-list` with a
 * `.portal-data-header`) and every `table.table` with a <thead> gets a small
 * control on the right edge of each heading but the last. Dragging it, or using
 * the arrow keys, or the Narrower / Wider buttons it opens, moves width between
 * that column and the next one. The total stays the same, so the list does not
 * grow wider and the last column (usually Actions) stays in view. The one
 * exception: where the columns' longest words cannot all fit (a narrow window,
 * say), the list or table scrolls sideways instead of letting text overlap.
 *
 * WHAT IS REMEMBERED, AND FOR HOW LONG
 *   The widths are kept in this tab's sessionStorage, under the page's path and
 *   the list's headings. They go when the tab is closed. Nothing is sent to the
 *   portal. The query string is left out of the key on purpose, so widths
 *   survive a filter or a page number.
 *
 * WHAT IT DOES NOT DO
 *   - Until somebody changes a list, its cells get no new class or style, so
 *     the page looks exactly as it did before this script existed.
 *   - Below 768px the rows stack and the headings are hidden: no controls, and
 *     saved widths have no effect (see portal.css). Printing ignores them too.
 *   - A list with no heading row has no named columns and is left alone.
 *   - A column cannot be made narrower than its longest word, so a money figure
 *     or a button is never split or covered.
 *
 * MARKUP A PAGE MAY ADD
 *   data-portal-cols="off"          on a list or table that must be left alone.
 *   data-portal-col-span="3"        on a cell that covers three columns (a
 *                                   "Total" row, say).
 * A row whose cells do not add up to the number of headings (a group heading,
 * "nothing found") is left as it is. Full-width `col-12` extras after the last
 * column are allowed and keep their own line.
 *
 * NOT REUSED: the browser's `resize` property. It works on one box, not a
 * column of boxes, and offers no keyboard way to use it.
 * ============================================================================= */

(function () {
    'use strict';

    var STORE    = 'portal-cols:';
    var MIN_PX   = 48;   // the smallest a column may be, whatever it holds
    var STEP_PX  = 16;   // one press of an arrow key
    var BIG_PX   = 64;   // with Shift
    var TAP_PX   = 32;   // one press of Narrower / Wider

    var root = document.querySelector('.portal-main');
    if (root === null) {
        return;
    }

    // One record per list or table, so that a second scan never sets one up twice.
    var known = new Map();
    var panel = null;
    var live = null;

    // ── Finding columns and cells ─────────────────────────────────────────

    /** The children of a row that are cells: not hidden fields, scripts or phone-only labels. */
    function cellsOf(row) {
        return Array.prototype.filter.call(row.children, function (el) {
            return el.tagName !== 'SCRIPT' && el.tagName !== 'TEMPLATE'
                && !(el.tagName === 'INPUT' && el.type === 'hidden')
                && !el.classList.contains('d-md-none');
        });
    }

    function isFullWidthExtra(el) {
        return el.classList.contains('col-12') && !/(^|\s)col-(sm|md|lg|xl|xxl)(-|\s|$)/.test(el.className);
    }

    function spanOf(el) {
        var n = parseInt(el.getAttribute('data-portal-col-span') || '1', 10);
        return n > 1 ? n : 1;
    }

    /** [cell, first column, columns covered] for a row that lines up with `count` headings, or null. */
    function columnsOfRow(row, count) {
        var cells = cellsOf(row);
        var out = [];
        var at = 0;
        var i = 0;
        for (; i < cells.length && at < count; i++) {
            var span = spanOf(cells[i]);
            out.push([cells[i], at, span]);
            at += span;
        }
        if (at !== count) {
            return null;
        }
        for (; i < cells.length; i++) {
            if (!isFullWidthExtra(cells[i])) {
                return null;
            }
        }
        return out;
    }

    function ownRows(list) {
        return Array.prototype.filter.call(list.querySelectorAll('.portal-data-row'), function (row) {
            return !row.classList.contains('portal-data-header') && row.closest('.portal-data-list') === list;
        });
    }

    function headerCells(el) {
        if (el.tagName === 'TABLE') {
            var head = el.tHead;
            if (head === null || head.rows.length === 0) {
                return [];
            }
            var cells = Array.prototype.slice.call(head.rows[head.rows.length - 1].cells);
            // A heading that spans columns means the columns cannot be named one by one.
            return cells.some(function (c) { return c.colSpan > 1; }) ? [] : cells;
        }
        var header = Array.prototype.filter.call(el.children, function (c) {
            return c.classList.contains('portal-data-header');
        })[0];
        return header === undefined ? [] : cellsOf(header);
    }

    // ── Remembering ───────────────────────────────────────────────────────

    // Storage can be refused (a privacy setting); the page must still work.
    function read(key) {
        try {
            var saved = JSON.parse(window.sessionStorage.getItem(key) || 'null');
            return saved !== null && Array.isArray(saved.w) ? saved.w : null;
        } catch (e) {
            return null;
        }
    }

    function write(key, widths) {
        try {
            if (widths === null) {
                window.sessionStorage.removeItem(key);
            } else {
                window.sessionStorage.setItem(key, JSON.stringify({ w: widths }));
            }
        } catch (e) { /* the widths still apply until the page is left */ }
    }

    // ── Applying widths ───────────────────────────────────────────────────

    /** Mark every heading and cell with the column it belongs to. */
    function mark(list) {
        var n = list.heads.length;
        if (list.table) {
            list.heads.forEach(function (th, i) {
                th.classList.add('portal-col');
                th.style.setProperty('--portal-col-w', 'var(--portal-col-' + i + ')');
            });
            return;
        }
        var rows = [list.heads[0].parentElement].concat(ownRows(list.el));
        rows.forEach(function (row) {
            var columns = columnsOfRow(row, n);
            if (columns === null) {
                return;
            }
            columns.forEach(function (c) {
                var cell = c[0];
                if (cell.classList.contains('portal-col')) {
                    return;
                }
                var w = [];
                var min = [];
                for (var i = c[1]; i < c[1] + c[2]; i++) {
                    w.push('var(--portal-col-' + i + ')');
                    min.push('var(--portal-col-min-' + i + ', 0px)');
                }
                var gaps = 'var(--portal-col-gap, 0px) * ' + (c[2] - 1);
                cell.classList.add('portal-col');
                // A cell over k columns gets their shares together, plus the
                // k-1 gaps between them, so it lines up with the headings.
                cell.style.setProperty('--portal-col-w', c[2] === 1 ? w[0] : 'calc(' + w.join(' + ') + ')');
                cell.style.setProperty('--portal-col-basis', c[2] === 1 ? '0px' : 'calc(' + gaps + ')');
                cell.style.setProperty('--portal-col-min',
                    c[2] === 1 ? min[0] : 'calc(' + min.join(' + ') + ' + ' + gaps + ')');
            });
        });
    }

    /** The smallest each column may be: its longest unbreakable thing, at least MIN_PX. */
    function measureFloors(list) {
        var floors = list.heads.map(function () { return MIN_PX; });
        var el = list.el;
        el.classList.add('portal-cols-measure');
        if (list.table) {
            list.heads.forEach(function (th, i) { floors[i] = Math.max(MIN_PX, Math.ceil(th.offsetWidth)); });
        } else {
            [list.heads[0].parentElement].concat(ownRows(el)).forEach(function (row) {
                var columns = columnsOfRow(row, list.heads.length);
                (columns || []).forEach(function (c) {
                    if (c[2] === 1) {
                        floors[c[1]] = Math.max(floors[c[1]], Math.ceil(c[0].getBoundingClientRect().width));
                    }
                });
            });
        }
        el.classList.remove('portal-cols-measure');
        return floors;
    }

    /** Is there anything to measure? Not on a phone, nor inside something closed. */
    function shown(list) {
        return list.heads[0].getClientRects().length > 0 && window.matchMedia('(min-width: 768px)').matches;
    }

    function apply(list) {
        if (list.widths === null) {
            return;
        }
        var el = list.el;
        var total = list.widths.reduce(function (a, b) { return a + b; }, 0);
        list.widths.forEach(function (w, i) {
            el.style.setProperty('--portal-col-' + i, list.table ? (100 * w / total).toFixed(3) + '%' : String(w));
        });
        if (!list.table) {
            el.style.setProperty('--portal-col-gap', window.getComputedStyle(list.heads[0].parentElement).columnGap);
        }
        mark(list);
        el.classList.add(list.table ? 'portal-cols-table' : 'portal-cols-set');
        if (shown(list)) {
            var floors = measureFloors(list);
            floors.forEach(function (f, i) { el.style.setProperty('--portal-col-min-' + i, f + 'px'); });
            makeRoom(list, floors, total);
        }
    }

    /**
     * When the columns cannot all fit (a narrow window, or long unbreakable
     * words), make the content wider than its box so that it scrolls sideways,
     * rather than letting words overlap or a column sit out of reach.
     */
    function makeRoom(list, floors, total) {
        var el = list.el;
        if (list.table) {
            // Widths are percentages of the table, so the table must be wide
            // enough for the column that is tightest against its smallest.
            var need = 0;
            floors.forEach(function (f, i) { need = Math.max(need, f * total / list.widths[i]); });
            // With a column at its smallest, `need` comes out at the present
            // width give or take a fraction of a pixel. Rounding that UP (an
            // earlier version also added a pixel to each floor) widened the
            // table on every further press, and the next press started from
            // the wider table: 60 presses trebled it.
            if (need > total && need - total <= 1) {
                need = total;
            }
            el.style.setProperty('--portal-table-min', Math.round(need) + 'px');
            var box = el.parentElement;
            if (window.getComputedStyle(box).overflowX === 'visible') {
                box.classList.add('portal-cols-scroll');
            }
            return;
        }
        // Every row, headings included, takes the same width, so they stay in line.
        var row = window.getComputedStyle(list.heads[0].parentElement);
        var wide = floors.reduce(function (a, b) { return a + b; }, 0)
            + (floors.length - 1) * (parseFloat(row.columnGap) || 0)
            + (parseFloat(row.paddingLeft) || 0) + (parseFloat(row.paddingRight) || 0)
            + (parseFloat(row.borderLeftWidth) || 0) + (parseFloat(row.borderRightWidth) || 0);
        el.style.setProperty('--portal-list-min', Math.ceil(wide) + 'px');
    }

    function reset(list) {
        var el = list.el;
        list.widths = null;
        write(list.key, null);
        el.classList.remove('portal-cols-set', 'portal-cols-table');
        list.heads.forEach(function (h, i) {
            el.style.removeProperty('--portal-col-' + i);
            el.style.removeProperty('--portal-col-min-' + i);
        });
        el.style.removeProperty('--portal-col-gap');
        el.style.removeProperty('--portal-list-min');
        el.style.removeProperty('--portal-table-min');
        if (list.table) {
            el.parentElement.classList.remove('portal-cols-scroll');
        }
        var marked = list.table ? list.heads : Array.prototype.filter.call(el.querySelectorAll('.portal-col'), function (c) {
            return c.closest('.portal-data-list') === el;
        });
        marked.forEach(function (c) {
            c.classList.remove('portal-col');
            c.style.removeProperty('--portal-col-w');
            c.style.removeProperty('--portal-col-basis');
            c.style.removeProperty('--portal-col-min');
        });
        say('Column widths reset');
    }

    // ── Changing a width ──────────────────────────────────────────────────

    /** What is on screen now: every adjustment starts here, so a floor in force is never lost. */
    function onScreen(list) {
        return list.heads.map(function (h) { return Math.round(h.getBoundingClientRect().width * 100) / 100; });
    }

    /** Move the divider after column i by `by` pixels from the widths in `from`. */
    function move(list, i, from, by, floors) {
        var pair = from[i] + from[i + 1];
        var left = Math.min(Math.max(from[i] + by, floors[i]), Math.max(floors[i], pair - floors[i + 1]));
        // Both already at their smallest: nothing to trade.
        if (pair - left < floors[i + 1] - 0.5 && by !== 0) {
            left = from[i];
        }
        var next = from.slice();
        next[i] = left;
        next[i + 1] = pair - left;
        list.widths = next;
        apply(list);
    }

    /** Get ready for a change: hold what is on screen, then find the smallest each may be. */
    function start(list) {
        list.widths = onScreen(list);
        apply(list);
        var floors = measureFloors(list);
        return { from: onScreen(list), floors: floors };
    }

    function keep(list, i) {
        write(list.key, list.widths);
        var now = onScreen(list);
        var total = now.reduce(function (a, b) { return a + b; }, 0);
        var name = list.names[i];
        say(name.charAt(0).toUpperCase() + name.slice(1) + ': ' + Math.round(100 * now[i] / total) + '% of the list');
    }

    function step(list, i, by) {
        var s = start(list);
        move(list, i, s.from, by, s.floors);
        keep(list, i);
    }

    function say(words) {
        if (live === null) {
            live = document.createElement('div');
            live.className = 'visually-hidden';
            live.setAttribute('aria-live', 'polite');
            document.body.appendChild(live);
        }
        live.textContent = words;
    }

    // ── The small panel (the way to do it without dragging, WCAG 2.5.7) ───

    function closePanel(focusBack) {
        if (panel === null) {
            return;
        }
        var opener = panel.opener;
        panel.box.remove();
        panel = null;
        if (focusBack) {
            opener.focus();
        }
    }

    function openPanel(list, i, handle) {
        closePanel(false);
        var box = document.createElement('div');
        box.className = 'portal-col-panel';
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-label', 'Width of ' + list.names[i]);
        [['narrow', 'Narrower'], ['wide', 'Wider'], ['reset', 'Reset all widths']].forEach(function (b) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm btn-outline-secondary';
            button.setAttribute('data-portal-col-do', b[0]);
            button.textContent = b[1];
            button.addEventListener('click', function () {
                if (b[0] === 'reset') {
                    reset(list);
                    closePanel(true);
                } else {
                    step(list, i, b[0] === 'wide' ? TAP_PX : -TAP_PX);
                    place();
                }
            });
            box.appendChild(button);
        });
        // The panel is added at the end of the page (the list would cut it off),
        // so it is not next to its button in the tab order. Escape, or tabbing
        // past either end of it, closes it and goes back to the button.
        box.addEventListener('keydown', function (e) {
            var leaving = e.key === 'Tab'
                && document.activeElement === (e.shiftKey ? box.firstElementChild : box.lastElementChild);
            if (e.key === 'Escape' || leaving) {
                e.preventDefault();
                closePanel(true);
            }
        });
        document.body.appendChild(box);
        panel = { box: box, opener: handle };
        place();
        box.querySelector('button').focus();
    }

    /** Keep the panel by its button: a change of width can scroll or reflow the page. */
    function place() {
        if (panel === null) {
            return;
        }
        if (!panel.opener.isConnected || panel.opener.getClientRects().length === 0) {
            closePanel(false);
            return;
        }
        var at = panel.opener.getBoundingClientRect();
        panel.box.style.top = Math.round(at.bottom + 4) + 'px';
        panel.box.style.left = Math.max(4, Math.min(Math.round(at.left), window.innerWidth - panel.box.offsetWidth - 4)) + 'px';
    }

    document.addEventListener('pointerdown', function (e) {
        if (panel !== null && !panel.box.contains(e.target) && e.target !== panel.opener) {
            closePanel(false);
        }
    });
    window.addEventListener('resize', place);
    window.addEventListener('scroll', place, true);

    // ── The control on each heading ───────────────────────────────────────

    function addHandle(list, i) {
        var handle = document.createElement('button');
        handle.type = 'button';
        handle.className = 'portal-col-handle';
        handle.setAttribute('aria-label', 'Adjust width of ' + list.names[i]);
        handle.title = 'Drag, or use the arrow keys, to change the width';
        var drag = null;
        var dragged = false;
        var rtl = function () { return window.getComputedStyle(list.el).direction === 'rtl' ? -1 : 1; };

        handle.addEventListener('pointerdown', function (e) {
            if (e.button !== 0) {
                return;
            }
            drag = { x: e.clientX, id: e.pointerId, s: null, before: list.widths };
            dragged = false;
            handle.setPointerCapture(e.pointerId);
        });
        handle.addEventListener('pointermove', function (e) {
            if (drag === null || e.pointerId !== drag.id) {
                return;
            }
            var by = (e.clientX - drag.x) * rtl();
            if (drag.s === null) {
                if (Math.abs(by) < 4) {
                    return;
                }
                closePanel(false);
                drag.s = start(list);
                dragged = true;
            }
            move(list, i, drag.s.from, by, drag.s.floors);
        });
        var finish = function (e) {
            if (drag === null || e.pointerId !== drag.id) {
                return;
            }
            if (drag.s !== null) {
                keep(list, i);
            }
            drag = null;
            // The click that follows a drag must not open the panel.
            window.setTimeout(function () { dragged = false; }, 0);
        };
        var cancel = function () {
            if (drag === null) {
                return;
            }
            var was = drag.before;
            var started = drag.s !== null;
            drag = null;
            if (started) {
                if (was === null) {
                    reset(list);
                } else {
                    list.widths = was;
                    apply(list);
                }
            }
        };
        handle.addEventListener('pointerup', finish);
        handle.addEventListener('pointercancel', cancel);
        handle.addEventListener('click', function (e) {
            e.preventDefault();
            if (!dragged) {
                openPanel(list, i, handle);
            }
        });
        handle.addEventListener('keydown', function (e) {
            // A drag given up with Escape must not swallow the next press.
            if (e.key === 'Enter' || e.key === ' ') {
                dragged = false;
            }
            if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
                e.preventDefault();
                closePanel(false);
                step(list, i, (e.key === 'ArrowRight' ? 1 : -1) * (e.shiftKey ? BIG_PX : STEP_PX) * rtl());
            } else if (e.key === 'Escape') {
                cancel();
                closePanel(false);
            }
        });
        // Not a name with "col-" in it: several styles match [class*="col-"].
        list.heads[i].classList.add('portal-colhead');
        list.heads[i].appendChild(handle);
    }

    // ── Setting lists up, including ones added later ──────────────────────

    var resizes = 'ResizeObserver' in window ? new window.ResizeObserver(function (entries) {
        entries.forEach(function (entry) {
            var list = known.get(entry.target);
            // A list that was closed, or a window that was a phone's width, can
            // be measured now.
            if (list !== undefined && list.widths !== null) {
                apply(list);
            }
        });
    }) : null;

    function setUp(el) {
        if (known.has(el) || el.getAttribute('data-portal-cols') === 'off') {
            return;
        }
        var heads = headerCells(el);
        if (heads.length < 2) {
            return;
        }
        // Read the headings BEFORE anything is added to them.
        // What each column is called: its words, or the name of an icon or tick
        // box in the heading, or else its place.
        var names = heads.map(function (h, i) {
            var inside = h.querySelector('[aria-label], [title]');
            var words = h.textContent.replace(/\s+/g, ' ').trim()
                || (h.getAttribute('aria-label') || h.getAttribute('title') || '')
                || (inside === null ? '' : inside.getAttribute('aria-label') || inside.getAttribute('title') || '');
            return words === '' ? 'column ' + (i + 1) : words + ' column';
        });
        var base = names.join('~');
        // Two lists with the same headings are told apart by their order on the
        // page, counted afresh so that a list drawn again keeps its place.
        var place = 1;
        known.forEach(function (other) {
            if (other.base === base && (other.el.compareDocumentPosition(el) & window.Node.DOCUMENT_POSITION_FOLLOWING)) {
                place += 1;
            }
        });
        var list = {
            el: el,
            table: el.tagName === 'TABLE',
            heads: heads,
            names: names,
            // The path already carries an organisation's part of the address.
            base: base,
            key: STORE + window.location.pathname + '|' + base + '#' + place,
            widths: null
        };
        known.set(el, list);
        for (var i = 0; i < heads.length - 1; i++) {
            addHandle(list, i);
        }
        var saved = read(list.key);
        if (saved !== null && saved.length === heads.length
            && saved.every(function (w) { return typeof w === 'number' && w > 0 && isFinite(w); })) {
            list.widths = saved;
            apply(list);
        }
        if (resizes !== null) {
            resizes.observe(el);
        }
    }

    function scan() {
        // A list that has been taken off the page is forgotten, so that its
        // replacement (a report preview run again) finds the same saved widths.
        known.forEach(function (list, el) {
            if (!el.isConnected) {
                known.delete(el);
            }
        });
        Array.prototype.forEach.call(root.querySelectorAll('.portal-data-list, table.table'), setUp);
        // Rows added to a list that has widths.
        known.forEach(function (list) {
            if (list.widths === null || list.table) {
                return;
            }
            var fresh = ownRows(list.el).some(function (row) {
                return row.querySelector(':scope > .portal-col') === null && columnsOfRow(row, list.heads.length) !== null;
            });
            if (fresh) {
                apply(list);
            }
        });
    }

    var queued = false;
    new window.MutationObserver(function () {
        if (!queued) {
            queued = true;
            window.requestAnimationFrame(function () {
                queued = false;
                scan();
            });
        }
    }).observe(root, { childList: true, subtree: true });

    scan();
}());
