/**
 * Path: web/public_html/assets/js/attendance-report.js
 *
 * The attendance report's chart (D-297, package R-3). 📈
 *
 * WHAT IT DOES. Reads the figures PHP wrote into <script id="attendance-report-data"
 * type="application/json">, and draws them with Chart.js (the portal's own copy,
 * loaded by Asset::chartJs()). It adds: a chart-type bar (bar, line, area,
 * stacked, pie, doughnut; each offered or not by PHP, with the reason printed),
 * a legend made of real buttons (aria-pressed) that hides a part in the chart
 * only, arrow keys that move along the chart and read each figure out in a
 * polite live region, a chart type remembered on this device, and a redraw when
 * the theme button is pressed.
 *
 * WHAT IT NEVER DOES.
 *   * It never writes HTML: every word goes through textContent, because type
 *     names are typed by people. The data block is parsed as JSON, never run.
 *   * It never asks another host for anything.
 *   * It never changes the table or the totals: they are drawn by PHP and are
 *     the complete figures. Without JavaScript, or if Chart.js did not load,
 *     the one sentence PHP printed stays and the table is all there.
 *   * Dates and grouping are NOT handled here: pressing "Show report" is an
 *     ordinary page load, so the address can be bookmarked.
 *
 * REMEMBERING. Only the chart type, in localStorage, for this organisation (the
 * key is written by PHP). A stored word is checked against the list PHP says is
 * offered NOW before it is used; anything else is ignored. Dates are not kept.
 *
 * The page's inline rule (CSP) allows scripts only from the portal itself, so
 * this file is a file and not an inline script. Colours are set through the
 * element's style PROPERTY (allowed), never through a style attribute.
 *
 * Package: WebMS Intra. Author: MWBM Partners Ltd (t/a MWservices).
 * Copyright 2026-present MWBM Partners Ltd (t/a MWservices). All Rights Reserved.
 */
(function () {
    'use strict';

    var dataEl = document.getElementById('attendance-report-data');
    var canvas = document.getElementById('attendance-report-canvas');
    var box = document.getElementById('attendance-report-chartbox');
    if (dataEl === null || canvas === null || box === null) {
        return;
    }
    var fallback = document.getElementById('attendance-report-fallback');
    var typeBar = document.getElementById('attendance-report-types');
    var legendEl = document.getElementById('attendance-report-legend');
    var statusEl = document.getElementById('attendance-report-status');

    var data;
    try {
        data = JSON.parse(dataEl.textContent || '');
    } catch (err) {
        return; // the sentence PHP printed stays
    }
    if (typeof window.Chart !== 'function') {
        if (fallback !== null) {
            fallback.textContent = (data.words && data.words.noChart) ? data.words.noChart : fallback.textContent;
        }
        return;
    }
    var Chart = window.Chart;

    var GREY = { light: '#8a8f98', dark: '#9aa0a8' };
    var chart = null;
    var current = 'bar';
    var hidden = {};     // key -> true for a part switched off in the chart
    var cursor = 0;      // the index the arrow keys are on
    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function dark() {
        return document.documentElement.getAttribute('data-bs-theme') === 'dark';
    }
    function colourOf(c) {
        var set = data.palette[dark() ? 'dark' : 'light'];
        if (typeof c === 'number' && c >= 0 && c < set.length) {
            return set[c];
        }
        return GREY[dark() ? 'dark' : 'light'];
    }
    function isPie(type) {
        return type === 'pie' || type === 'doughnut';
    }
    function offered(type) {
        return Object.prototype.hasOwnProperty.call(data.kinds, type) && data.kinds[type].ok === true;
    }
    function say(text) {
        if (statusEl !== null) {
            statusEl.textContent = text;
        }
    }
    function number(v) {
        try {
            return new Intl.NumberFormat(document.documentElement.lang || undefined).format(v);
        } catch (err) {
            return String(v);
        }
    }

    // The remembered chart type: read, then checked against what is offered now.
    function remembered() {
        try {
            var w = window.localStorage.getItem(data.storageKey);
            if (typeof w === 'string' && offered(w)) {
                return w;
            }
        } catch (err) {
            // storage can be switched off; the default is used
        }
        return null;
    }
    function remember(type) {
        try {
            window.localStorage.setItem(data.storageKey, type);
        } catch (err) {
            // storage can be switched off; nothing is lost but the memory
        }
    }

    function entries(type) {
        // What the legend lists: the parts of a bar or line, or the slices of a pie.
        var out = [];
        var i;
        if (isPie(type)) {
            for (i = 0; i < data.pie.labels.length; i += 1) {
                out.push({ key: 'slice:' + data.pie.labels[i], label: data.pie.labels[i], c: data.pie.c[i] });
            }
        } else {
            for (i = 0; i < data.datasets.length; i += 1) {
                var ds = data.datasets[i];
                out.push({ key: ds.key, label: ds.label, c: Array.isArray(ds.c) ? ds.c[0] : ds.c });
            }
        }
        return out;
    }

    function configFor(type) {
        var pieLike = isPie(type);
        var datasets;
        var i;
        if (pieLike) {
            var bg = [];
            for (i = 0; i < data.pie.c.length; i += 1) {
                bg.push(colourOf(data.pie.c[i]));
            }
            datasets = [{
                label: 'Headcount',
                data: data.pie.data.slice(),
                backgroundColor: bg,
                borderColor: dark() ? '#212529' : '#ffffff',
                borderWidth: 2 // a gap between slices, as the pale colours need
            }];
        } else {
            datasets = data.datasets.map(function (ds) {
                var perBar = Array.isArray(ds.c);
                var fill = perBar ? ds.c.map(colourOf) : colourOf(ds.c);
                return {
                    label: ds.label,
                    data: ds.data.slice(),
                    backgroundColor: fill,
                    borderColor: perBar ? fill : colourOf(ds.c),
                    borderWidth: type === 'line' || type === 'area' ? 2 : 0,
                    fill: type === 'area',
                    tension: 0.2,
                    pointRadius: 3
                };
            });
        }
        var stacked = type === 'stacked';
        return {
            type: pieLike ? type : (type === 'line' || type === 'area' ? 'line' : 'bar'),
            data: { labels: pieLike ? data.pie.labels.slice() : data.labels.slice(), datasets: datasets },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: reduced ? false : undefined,
                plugins: { legend: { display: false } },
                scales: pieLike ? {} : {
                    x: { stacked: stacked },
                    y: { stacked: stacked, beginAtZero: true, ticks: { precision: 0 } }
                }
            }
        };
    }

    function applyHidden() {
        if (chart === null) {
            return;
        }
        var list = entries(current);
        var i;
        for (i = 0; i < list.length; i += 1) {
            var off = hidden[list[i].key] === true;
            if (isPie(current)) {
                if (chart.getDataVisibility(i) === off) {
                    chart.toggleDataVisibility(i);
                }
            } else {
                chart.setDatasetVisibility(i, !off);
            }
        }
        chart.update();
    }

    function buildLegend() {
        if (legendEl === null) {
            return;
        }
        while (legendEl.firstChild !== null) {
            legendEl.removeChild(legendEl.firstChild);
        }
        entries(current).forEach(function (entry) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-sm btn-outline-secondary';
            b.setAttribute('aria-pressed', hidden[entry.key] === true ? 'false' : 'true');
            b.setAttribute('data-legend-key', entry.key);
            var sw = document.createElement('span');
            sw.className = 'd-inline-block rounded-1 me-1 align-middle';
            sw.style.width = '0.8rem';
            sw.style.height = '0.8rem';
            sw.style.backgroundColor = colourOf(entry.c);
            sw.setAttribute('aria-hidden', 'true');
            b.appendChild(sw);
            b.appendChild(document.createTextNode(entry.label));
            b.addEventListener('click', function () {
                hidden[entry.key] = hidden[entry.key] !== true;
                b.setAttribute('aria-pressed', hidden[entry.key] === true ? 'false' : 'true');
                applyHidden();
                markType();   // the "as on screen" PDF button and form carry what is switched off, so update them now
                say(entry.label + (hidden[entry.key] === true ? ' hidden in the chart. The table is unchanged.' : ' shown in the chart.'));
            });
            legendEl.appendChild(b);
        });
    }

    function markType() {
        if (typeBar === null) {
            return;
        }
        Array.prototype.forEach.call(typeBar.querySelectorAll('[data-chart-type]'), function (b) {
            b.setAttribute('aria-pressed', b.getAttribute('data-chart-type') === current ? 'true' : 'false');
            b.classList.toggle('active', b.getAttribute('data-chart-type') === current);
        });
        // The "as on screen" PDF links and form carry the chart type and the parts switched off.
        var off = Object.keys(hidden).filter(function (k) { return hidden[k] === true; });
        Array.prototype.forEach.call(document.querySelectorAll('a[data-chart-link]'), function (a) {
            try {
                var u = new URL(a.getAttribute('href'), window.location.href);
                u.searchParams.set('chart', current);
                u.searchParams.delete('hide');
                u.searchParams.delete('hide[]');
                off.forEach(function (name) { u.searchParams.append('hide[]', name); });
                a.setAttribute('href', u.pathname + u.search);
            } catch (err) {
                // leave the link as PHP wrote it
            }
        });
        Array.prototype.forEach.call(document.querySelectorAll('form[data-chart-form]'), function (f) {
            Array.prototype.forEach.call(f.querySelectorAll('input[data-js-added]'), function (i) { i.remove(); });
            var add = function (name, value) {
                var i = document.createElement('input');
                i.type = 'hidden';
                i.name = name;
                i.value = value;
                i.setAttribute('data-js-added', '1');
                f.appendChild(i);
            };
            add('chart', current);
            off.forEach(function (name) { add('hide[]', name); });
        });
    }

    function draw() {
        if (chart !== null) {
            chart.destroy();
            chart = null;
        }
        Chart.defaults.color = dark() ? '#dee2e6' : '#495057';
        Chart.defaults.borderColor = dark() ? 'rgba(255,255,255,0.15)' : 'rgba(0,0,0,0.1)';
        chart = new Chart(canvas, configFor(current));
        buildLegend();
        markType();
        applyHidden();
    }

    function setType(type) {
        if (!offered(type)) {
            return;
        }
        current = type;
        remember(type);
        cursor = 0;
        draw();
        say(type + ' chart.');
    }

    // ── keyboard: left and right move along the chart and read the figure out ──
    function announce() {
        var pieLike = isPie(current);
        var count = pieLike ? data.pie.labels.length : data.labels.length;
        if (count === 0) {
            return;
        }
        cursor = Math.max(0, Math.min(count - 1, cursor));
        var text;
        var active = [];
        if (pieLike) {
            text = data.pie.labels[cursor] + ': ' + number(data.pie.data[cursor]);
            active.push({ datasetIndex: 0, index: cursor });
        } else {
            var bits = [];
            data.datasets.forEach(function (ds, di) {
                if (hidden[ds.key] !== true) {
                    bits.push(ds.label + ' ' + number(ds.data[cursor]));
                    active.push({ datasetIndex: di, index: cursor });
                }
            });
            text = data.labels[cursor] + ': ' + bits.join(', ');
        }
        if (chart !== null) {
            chart.setActiveElements(active);
            if (chart.tooltip) {
                chart.tooltip.setActiveElements(active, { x: 0, y: 0 });
            }
            chart.update();
        }
        say(text);
    }
    canvas.addEventListener('keydown', function (ev) {
        var count = isPie(current) ? data.pie.labels.length : data.labels.length;
        if (ev.key === 'ArrowRight') {
            cursor = Math.min(count - 1, cursor + 1);
        } else if (ev.key === 'ArrowLeft') {
            cursor = Math.max(0, cursor - 1);
        } else if (ev.key === 'Home') {
            cursor = 0;
        } else if (ev.key === 'End') {
            cursor = Math.max(0, count - 1);
        } else {
            return;
        }
        ev.preventDefault();
        announce();
    });

    if (typeBar !== null) {
        Array.prototype.forEach.call(typeBar.querySelectorAll('[data-chart-type]'), function (b) {
            b.addEventListener('click', function () {
                setType(b.getAttribute('data-chart-type') || '');
            });
        });
        typeBar.hidden = false;
    }

    // ── start ──
    current = remembered() || (offered(data.defaultType) ? data.defaultType : 'bar');
    if (!offered(current)) {
        // Nothing can be drawn (no records in these dates): leave the sentence PHP wrote.
        if (fallback !== null) {
            fallback.textContent = data.summary;
        }
        if (typeBar !== null) {
            typeBar.hidden = false;
        }
        return;
    }
    if (fallback !== null) {
        fallback.hidden = true;
    }
    box.hidden = false;
    draw();

    // The theme button changes data-bs-theme on <html>: redraw in the other colours.
    if (typeof MutationObserver === 'function') {
        new MutationObserver(function () {
            draw();
        }).observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });
    }
}());
