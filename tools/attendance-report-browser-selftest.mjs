/**
 * The attendance report's chart script, driven in a REAL browser (D-297, package R-3).
 *
 * Path: tools/attendance-report-browser-selftest.mjs
 *
 * WHAT IT RUNS. The portal's real script (web/public_html/assets/js/attendance-report.js) and the
 * portal's real Chart.js 4.6.3, loaded by the tag Asset::chartJs() really writes (read by running php),
 * on a fixture page that copies the report page's chart markup and carries a data block shaped as the
 * page writes it, under a strict page rule (scripts only from the portal itself or with the page's
 * nonce, nothing from outside). The signed-in report page needs a database and a sign-in, which a
 * browser test should not (same technique as tools/attendance-label-browser-selftest.mjs); the page's
 * own HTML and the data block's contents are driven over real HTTP by tools/attendance-report-selftest.php.
 *
 * PROVES: the chart draws pixels; every offered type switches (bar, line, area, stacked, pie, doughnut)
 * and a type that is not offered cannot be chosen; a legend button hides a part in the chart and the
 * table is not touched, and brings it back; the chosen type survives a reload; a made-up stored word and
 * a stored type that is not offered now are ignored; the arrow keys read out the right figure in the
 * polite live region; pressing the theme button's change (data-bs-theme) redraws in the dark colours;
 * type names are text, never markup (an <img onerror> in a name does nothing); with JavaScript off the
 * table is all there and the one-sentence fallback shows; every address the browser asked for is the
 * portal's own (all requests recorded, not the page text searched); no console error and no page-rule
 * violation.
 * CANNOT SHOW: the real signed-in page (see above), and a real screen reader (the labels and the live
 * region's text are checked, not how they are spoken).
 *
 * Run: CHROME_PATH=/usr/bin/google-chrome CHROME_NO_SANDBOX=1 node tools/attendance-report-browser-selftest.mjs
 */
import { spawn, spawnSync } from 'node:child_process';
import { createServer } from 'node:http';
import { readFile, mkdtemp, rm } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { randomBytes } from 'node:crypto';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

const BROWSERS = [
    process.env.CHROME_PATH,
    '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/usr/bin/google-chrome', '/usr/bin/google-chrome-stable',
    '/usr/bin/chromium', '/usr/bin/chromium-browser', '/snap/bin/chromium',
].filter((p) => typeof p === 'string' && p !== '');
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const VENDOR = path.join(ROOT, 'web', 'public_html', 'assets', 'vendor', 'chartjs', 'chart-4.6.3.umd.min.js');
const SCRIPT = path.join(ROOT, 'web', 'public_html', 'assets', 'js', 'attendance-report.js');
const PAGE = path.join(ROOT, 'web', '_apps', 'attendance', 'report.php');

let passed = 0;
let failed = 0;
function check(name, got, want) {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { passed += 1; console.log(`  ✓ ${name}`); }
    else {
        failed += 1;
        console.log(`  ✗ ${name}\n      wanted: ${JSON.stringify(want)}\n      got:    ${JSON.stringify(got)}`);
    }
}

class Browser {
    constructor(ws) {
        this.ws = ws; this.next = 1; this.replies = new EventTarget(); this.session = null; this.errors = []; this.urls = [];
        ws.addEventListener('message', (event) => {
            const msg = JSON.parse(event.data);
            if (msg.method === 'Runtime.exceptionThrown') {
                const d = msg.params?.exceptionDetails ?? {};
                this.errors.push(`uncaught: ${d.exception?.description ?? d.text ?? 'unknown'}`); return;
            }
            if (msg.method === 'Runtime.consoleAPICalled' && msg.params?.type === 'error') {
                this.errors.push(`console.error: ${(msg.params.args ?? []).map((a) => a.value ?? a.description ?? '?').join(' ')}`); return;
            }
            if (msg.method === 'Log.entryAdded' && msg.params?.entry?.level === 'error') {
                this.errors.push(`log: ${msg.params.entry.text} ${msg.params.entry.url ?? ''}`); return;
            }
            if (msg.method === 'Network.requestWillBeSent') { this.urls.push(msg.params.request.url); return; }
            if (Number.isInteger(msg.id)) { this.replies.dispatchEvent(new CustomEvent(`reply:${msg.id}`, { detail: msg })); }
        });
    }
    send(method, params = {}, useSession = true) {
        const id = this.next; this.next += 1;
        const frame = { id, method, params };
        if (useSession && this.session !== null) { frame.sessionId = this.session; }
        return new Promise((resolve, reject) => {
            const name = `reply:${id}`;
            const answered = (e) => { clearTimeout(timer); const m = e.detail; m.error ? reject(new Error(`${method}: ${m.error.message}`)) : resolve(m.result); };
            const timer = setTimeout(() => { this.replies.removeEventListener(name, answered); reject(new Error(`${method}: no answer within 20s`)); }, 20000);
            this.replies.addEventListener(name, answered, { once: true });
            this.ws.send(JSON.stringify(frame));
        });
    }
    async evaluate(expression) {
        const r = await this.send('Runtime.evaluate', {
            expression: `(async function(){var v = await (async function(){${expression}})(); return JSON.stringify(v === undefined ? null : v);})()`,
            returnByValue: true, awaitPromise: true,
        });
        if (r.exceptionDetails !== undefined) { throw new Error(`page threw: ${r.exceptionDetails.text} ${r.exceptionDetails.exception?.description ?? ''}`); }
        return JSON.parse(r.result.value);
    }
    async goto(url) {
        await this.send('Page.navigate', { url });
        for (let i = 0; i < 100; i += 1) {
            const ready = await this.evaluate('return document.readyState === "complete" && location.href.length > 0;').catch(() => false);
            if (ready === true) { await sleep(500); return; }
            await sleep(100);
        }
        throw new Error(`${url}: never finished loading`);
    }
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function portalTag() {
    const r = spawnSync('php', ['-r', 'require $argv[1]; echo Portal\\Core\\Asset::chartJs();', path.join(ROOT, 'web', '_core', 'Asset.php')], { encoding: 'utf8' });
    if (r.status !== 0) { throw new Error(`php could not print the tag: ${r.stderr}`); }
    return r.stdout;
}

const PALETTE = {
    light: ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'],
    dark: ['#338ced', '#e76624', '#00a888', '#d28e05', '#e24d8b', '#0aac23', '#9887ef', '#eb6263'],
};
const EVIL = '<img src=x onerror="window.__pwn=1">';
function kinds(over) {
    const base = {
        bar: { label: 'Bar', ok: true, why: '' }, line: { label: 'Line', ok: true, why: '' }, area: { label: 'Area', ok: true, why: '' },
        stacked: { label: 'Stacked', ok: true, why: '' }, pie: { label: 'Pie', ok: true, why: '' }, doughnut: { label: 'Doughnut', ok: true, why: '' },
    };
    for (const k of Object.keys(over)) { base[k] = { ...base[k], ok: false, why: over[k] }; }
    return base;
}
// The same shape report.php writes (checked against the page's source below).
function dataFor(scenario) {
    const labels = ['Jan 2026', 'Feb 2026', 'Mar 2026', 'Apr 2026'];
    const common = { defaultType: 'bar', palette: PALETTE, storageKey: 'attendanceReportChart:1', words: { noChart: 'The chart could not be drawn here. The table below holds every figure.' } };
    if (scenario === 'split') {
        return { ...common, labels, summary: 'Headcount by month: 90 people.',
            datasets: [
                { key: 'type:1', label: 'Divine Service', data: [10, 20, 5, 0], c: 0 },
                { key: 'type:2', label: EVIL, data: [3, 2, 40, 10], c: 1 },
            ],
            pie: { labels: ['Divine Service', EVIL], data: [35, 55], c: [0, 1], keys: [] },
            kinds: kinds({}) };
    }
    if (scenario === 'compare') {
        return { ...common, labels, summary: 'Headcount by month, compared.',
            datasets: [
                { key: 'main', label: '1 Jan 2026 to 30 Apr 2026', data: [13, 22, 45, 10], c: 0 },
                { key: 'compare', label: '1 Jan 2025 to 30 Apr 2025', data: [9, 18, 30, 8], c: 1 },
            ],
            pie: { labels: [], data: [], c: [], keys: [] },
            kinds: kinds({ area: 'An area is not offered when comparing two periods.', stacked: 'Stacked bars are not offered when comparing two periods.',
                pie: 'A pie shows the shares of one period, so it is not offered when comparing two.', doughnut: 'A doughnut shows the shares of one period, so it is not offered when comparing two.' }) };
    }
    if (scenario === 'empty') {
        const none = 'There are no attendance records in these dates, so there is nothing to draw.';
        return { ...common, labels: [], summary: 'There are no attendance records between 1 Jan 2031 and 31 Jan 2031.', datasets: [{ key: 'headcount', label: 'Headcount', data: [], c: 0 }],
            pie: { labels: [], data: [], c: [], keys: [] }, kinds: kinds({ bar: none, line: none, area: none, stacked: none, pie: none, doughnut: none }) };
    }
    return { ...common, labels, summary: 'Headcount by month: 90 people.',
        datasets: [{ key: 'headcount', label: 'Headcount', data: [13, 22, 45, 10], c: 0 }],
        pie: { labels: [], data: [], c: [], keys: [] },
        kinds: kinds({ stacked: 'Stacked bars need a split by service type, class or age group.', pie: 'A pie needs a split.', doughnut: 'A doughnut needs a split.' }) };
}

function html(scenario, nonce, tag) {
    const d = dataFor(scenario);
    const json = JSON.stringify(d).replace(/</g, '\\u003C').replace(/&/g, '\\u0026').replace(/'/g, '\\u0027').replace(/"/g, '\\u0022').replace(/\\u0022/g, '\\u0022');
    // JSON.stringify output keeps its own quotes: only characters INSIDE strings may be escaped, so escape
    // < and & everywhere (they never occur outside strings) and leave the quotes alone.
    const safe = JSON.stringify(d).replace(/</g, '\\u003C').replace(/&/g, '\\u0026').replace(/'/g, '\\u0027');
    void json;
    const buttons = Object.entries(d.kinds).map(([k, v]) => `<button type="button" class="btn" data-chart-type="${k}" aria-pressed="false"${v.ok ? '' : ` disabled title="${v.why}"`}>${v.label}</button>`).join('');
    return `<!doctype html><html lang="en" data-bs-theme="light"><head><meta charset="utf-8"><title>fixture</title><link rel="icon" href="data:,"><link rel="stylesheet" href="/fixture.css"></head><body>
<a href="/attendance/report/pdf?from=2026-01-01&amp;to=2026-04-30" data-chart-link="1" id="pdf">PDF</a>
<form action="/attendance/report/pdf" id="pdfform" data-chart-form="1"><input type="hidden" name="from" value="2026-01-01"></form>
<div id="attendance-report-types" hidden>${buttons}</div>
<p id="attendance-report-fallback">The chart needs JavaScript. Without it, the table below holds every figure.</p>
<div id="attendance-report-chartbox" hidden>
  <div class="ratio"><canvas id="attendance-report-canvas" role="img" tabindex="0" aria-label="${d.summary}" aria-describedby="attendance-report-keys"></canvas></div>
  <div id="attendance-report-legend" role="group"></div>
  <p id="attendance-report-keys">keys</p>
  <div id="attendance-report-status" role="status" aria-live="polite"></div>
</div>
<div id="attendance-report-table"><p>Jan 2026: 13</p><p>Feb 2026: 22</p><p>Mar 2026: 45</p><p>Apr 2026: 10</p></div>
<script type="application/json" id="attendance-report-data" nonce="${nonce}">${safe}</script>
${tag}
<script src="/assets/js/attendance-report.js" defer></script>
</body></html>`;
}

async function main() {
    if (typeof WebSocket === 'undefined') { console.error(`REFUSED: this node (${process.version}) has no global WebSocket.`); process.exit(2); }
    const browserPath = BROWSERS.find((p) => existsSync(p));
    if (browserPath === undefined) { console.error('REFUSED: no Chromium-family browser found. Set CHROME_PATH.'); process.exit(2); }
    console.log(`Browser: ${browserPath}`);

    const work = await mkdtemp(path.join(tmpdir(), 'att-report-'));
    const chartFile = await readFile(VENDOR);
    const scriptFile = await readFile(SCRIPT);
    const tag = portalTag();
    const nonce = randomBytes(16).toString('hex');
    const served = [];
    const server = createServer((req, res) => {
        const u = new URL(req.url, 'http://x');
        served.push(u.pathname);
        if (u.pathname === '/assets/vendor/chartjs/chart-4.6.3.umd.min.js') { res.writeHead(200, { 'Content-Type': 'text/javascript' }); res.end(chartFile); return; }
        if (u.pathname === '/assets/js/attendance-report.js') { res.writeHead(200, { 'Content-Type': 'text/javascript' }); res.end(scriptFile); return; }
        if (u.pathname === '/fixture.css') { res.writeHead(200, { 'Content-Type': 'text/css' }); res.end('.ratio{position:relative;width:100%;height:320px}'); return; }
        if (u.pathname === '/p') {
            // The page rule: scripts only from the portal itself or with the page's nonce; nothing from outside.
            res.writeHead(200, {
                'Content-Type': 'text/html; charset=utf-8',
                'Content-Security-Policy': `default-src 'none'; script-src 'self' 'nonce-${nonce}'; style-src 'self'; img-src 'self' data:; connect-src 'self'`,
            });
            res.end(html(u.searchParams.get('s') ?? 'month', nonce, tag)); return;
        }
        res.writeHead(404); res.end('no');
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    const base = `http://127.0.0.1:${server.address().port}`;
    const args = ['--headless=new', '--remote-debugging-port=0', `--user-data-dir=${path.join(work, 'profile')}`,
        '--no-first-run', '--no-default-browser-check', '--disable-gpu'];
    if (process.getuid?.() === 0 || process.env.CHROME_NO_SANDBOX === '1') { args.push('--no-sandbox'); }
    const proc = spawn(browserPath, args, { stdio: ['ignore', 'ignore', 'pipe'] });
    let said = '';
    proc.stderr.on('data', (c) => { if (said.length < 200000) { said += c; } });
    const stop = async () => {
        const ended = new Promise((r) => { proc.once('exit', r); setTimeout(r, 5000); });
        try { proc.kill('SIGTERM'); } catch { /* gone */ }
        await ended; try { server.close(); } catch { /* closed */ }
        for (let i = 0; i < 20; i += 1) { try { await rm(work, { recursive: true, force: true }); return; } catch { await sleep(250); } }
        console.log(`NOTE: could not remove ${work} — please delete it by hand.`);
    };

    // Helpers that run in the page.
    const CHART = 'var c = window.Chart.getChart(document.getElementById("attendance-report-canvas"));';
    const PIXELS = `var cv = document.getElementById("attendance-report-canvas"); var d = cv.getContext("2d").getImageData(0, 0, cv.width, cv.height).data, n = 0; for (var i = 3; i < d.length; i += 4) { if (d[i] !== 0) { n += 1; } } return n;`;
    const click = (type) => `document.querySelector('[data-chart-type="${type}"]').click(); return 1;`;
    const state = `${CHART} return c ? { type: c.config.type, stacked: !!(c.options.scales && c.options.scales.x && c.options.scales.x.stacked), fill: c.config.data.datasets[0].fill, id: c.id } : null;`;

    try {
        let wsUrl = null;
        for (let i = 0; i < 200 && wsUrl === null; i += 1) {
            const m = /DevTools listening on (ws:\/\/127\.0\.0\.1:\d+\/\S+)\s/.exec(said);
            if (m) { wsUrl = m[1]; } else { await sleep(100); }
        }
        if (wsUrl === null) { throw new Error('the browser never opened its debugging port'); }
        const socket = new WebSocket(wsUrl);
        await new Promise((res, rej) => { socket.addEventListener('open', res); socket.addEventListener('error', () => rej(new Error('could not attach'))); });
        const b = new Browser(socket);
        const t = await b.send('Target.createTarget', { url: 'about:blank' }, false);
        b.session = (await b.send('Target.attachToTarget', { targetId: t.targetId, flatten: true }, false)).sessionId;
        await b.send('Page.enable'); await b.send('Runtime.enable'); await b.send('Network.enable'); await b.send('Log.enable');
        // Less motion asked for: also exercises the script's own "no animation" path, and makes pixel counts steady.
        await b.send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }] });

        console.log('S. The page\'s data block and the fixture have the same shape');
        const src = await readFile(PAGE, 'utf8');
        const keys = ['labels', 'datasets', 'pie', 'kinds', 'defaultType', 'summary', 'storageKey', 'palette', 'words'];
        check('S1 report.php writes every key this test (and the script) reads', keys.every((k) => new RegExp(`'${k}'\\s*=>`).test(src)), true);
        check('S2 report.php loads the chart script as a file and writes the portal\'s own tag', /Asset::chartJs\(\)/.test(src) && /\/assets\/js\/attendance-report\.js/.test(src), true);
        check('S3 the fixture\'s palette is the page\'s (all sixteen colours)', [...PALETTE.light, ...PALETTE.dark].every((c) => src.includes(`'${c}'`)), true);

        console.log('A. A plain monthly chart');
        await b.goto(`${base}/p?s=month`);
        check('A1 window.Chart is 4.6.3 and the chart was drawn', await b.evaluate(`${CHART} return [window.Chart.version, c ? c.config.type : null];`), ['4.6.3', 'bar']);
        check('A2 the chart box and type bar are shown, the fallback sentence is hidden', await b.evaluate('return [!document.getElementById("attendance-report-chartbox").hidden, !document.getElementById("attendance-report-types").hidden, document.getElementById("attendance-report-fallback").hidden];'), [true, true, true]);
        check('A3 the chart painted pixels', (await b.evaluate(PIXELS)) > 500, true);
        check('A4 the bar button is pressed; the unavailable ones are disabled with their reason', await b.evaluate(`var o = {}; document.querySelectorAll('[data-chart-type]').forEach(function (x) { o[x.getAttribute('data-chart-type')] = [x.getAttribute('aria-pressed'), x.disabled, x.title]; }); return o;`),
            { bar: ['true', false, ''], line: ['false', false, ''], area: ['false', false, ''], stacked: ['false', true, 'Stacked bars need a split by service type, class or age group.'], pie: ['false', true, 'A pie needs a split.'], doughnut: ['false', true, 'A doughnut needs a split.'] });
        check('A5 the canvas is an image with a one-sentence summary, and can take the keyboard', await b.evaluate('var c = document.getElementById("attendance-report-canvas"); return [c.getAttribute("role"), c.getAttribute("aria-label"), c.tabIndex];'), ['img', 'Headcount by month: 90 people.', 0]);

        for (const [type, want] of [['line', { type: 'line', fill: false }], ['area', { type: 'line', fill: true }]]) {
            await b.evaluate(click(type)); await sleep(300);
            const s = await b.evaluate(state);
            check(`A6 ${type}: switches at once`, { type: s.type, fill: s.fill }, want);
            check(`A7 ${type}: paints pixels`, (await b.evaluate(PIXELS)) > 300, true);
        }
        await b.evaluate(click('stacked')); await sleep(200);
        check('A8 a type that is not offered cannot be chosen (stacked stays off, the chart stays an area)', (await b.evaluate(state)).type, 'line');

        console.log('B. Legend buttons, the table, and remembering');
        await b.goto(`${base}/p?s=split`);
        check('B1 the legend is real buttons, one for each part, all on', await b.evaluate('return Array.prototype.map.call(document.querySelectorAll("#attendance-report-legend button"), function (x) { return [x.tagName, x.getAttribute("aria-pressed")]; });'), [['BUTTON', 'true'], ['BUTTON', 'true']]);
        const tableBefore = await b.evaluate('return document.getElementById("attendance-report-table").textContent;');
        await b.evaluate('document.querySelector("#attendance-report-legend button").click(); return 1;'); await sleep(200);
        check('B2 turning a part off hides it in the chart only', await b.evaluate(`${CHART} return [c.isDatasetVisible(0), c.isDatasetVisible(1), document.querySelector("#attendance-report-legend button").getAttribute("aria-pressed")];`), [false, true, 'false']);
        check('B2b the PDF form and link carry the part just switched off AT ONCE (not only after the chart is next redrawn), by its key', await b.evaluate('var f = new FormData(document.getElementById("pdfform")); return [f.getAll("hide[]"), new URL(document.getElementById("pdf").href).searchParams.getAll("hide[]"), document.querySelector("#attendance-report-legend button").getAttribute("data-legend-key")];'), [['type:1'], ['type:1'], 'type:1']);
        check('B3 the table is exactly as it was', await b.evaluate('return document.getElementById("attendance-report-table").textContent;'), tableBefore);
        check('B4 the change is announced, and says the table is unchanged', (await b.evaluate('return document.getElementById("attendance-report-status").textContent;')).includes('The table is unchanged'), true);
        await b.evaluate('document.querySelector("#attendance-report-legend button").click(); return 1;'); await sleep(200);
        check('B5 turning it back on shows it again', await b.evaluate(`${CHART} return c.isDatasetVisible(0);`), true);
        check('B5b ... and the PDF form no longer carries it', await b.evaluate("return document.querySelectorAll('#pdfform input[name=\"hide[]\"]').length;"), 0);
        await b.evaluate(click('stacked')); await sleep(300);
        let s = await b.evaluate(state);
        check('B6 with a split, stacked is offered and stacks', [s.type, s.stacked], ['bar', true]);
        await b.evaluate(click('doughnut')); await sleep(300);
        s = await b.evaluate(state);
        check('B7 doughnut draws shares of the whole period (two slices) and paints pixels', [s.type, await b.evaluate(`${CHART} return c.data.datasets[0].data;`), (await b.evaluate(PIXELS)) > 300], ['doughnut', [35, 55], true]);
        check('B8 the legend now lists the slices, still buttons', await b.evaluate('return document.querySelectorAll("#attendance-report-legend button").length;'), 2);
        await b.evaluate('document.querySelectorAll("#attendance-report-legend button")[1].click(); return 1;'); await sleep(200);
        check('B9 turning a slice off hides it', await b.evaluate(`${CHART} return [c.getDataVisibility(0), c.getDataVisibility(1)];`), [true, false]);
        await b.evaluate(click('pie')); await sleep(300);
        check('B10 pie switches', (await b.evaluate(state)).type, 'pie');
        check('B11 the choice is remembered on this device (stored as the one word)', await b.evaluate('return window.localStorage.getItem("attendanceReportChart:1");'), 'pie');
        await b.goto(`${base}/p?s=split`);
        check('B12 after a reload the same type is drawn', (await b.evaluate(state)).type, 'pie');
        await b.evaluate('window.localStorage.setItem("attendanceReportChart:1", "<img src=x onerror=window.__pwn=1>"); return 1;');
        await b.goto(`${base}/p?s=split`);
        check('B13 a made-up stored word is ignored (the default bar is drawn)', (await b.evaluate(state)).type, 'bar');
        await b.evaluate('window.localStorage.setItem("attendanceReportChart:1", "pie"); return 1;');
        await b.goto(`${base}/p?s=compare`);
        check('B14 a stored type that is not offered now (pie while comparing) is ignored', (await b.evaluate(state)).type, 'bar');
        check('B15 comparing: pie, doughnut, stacked and area are disabled and say why', await b.evaluate('return Array.prototype.map.call(document.querySelectorAll("[data-chart-type]:disabled"), function (x) { return x.getAttribute("data-chart-type") + ": " + x.title; });'),
            ['area: An area is not offered when comparing two periods.', 'stacked: Stacked bars are not offered when comparing two periods.', 'pie: A pie shows the shares of one period, so it is not offered when comparing two.', 'doughnut: A doughnut shows the shares of one period, so it is not offered when comparing two.']);
        check('B16 comparing draws two series', await b.evaluate(`${CHART} return c.data.datasets.length;`), 2);
        await b.evaluate('window.localStorage.removeItem("attendanceReportChart:1"); return 1;');

        console.log('C. Keyboard, theme, links');
        await b.goto(`${base}/p?s=month`);
        await b.evaluate('document.getElementById("attendance-report-canvas").focus(); return 1;');
        const arrow = (k) => `document.getElementById("attendance-report-canvas").dispatchEvent(new KeyboardEvent("keydown", { key: "${k}", bubbles: true, cancelable: true })); return document.getElementById("attendance-report-status").textContent;`;
        await b.evaluate(arrow('ArrowRight'));
        check('C1 the right arrow reads out the next figure in the live region', await b.evaluate(arrow('ArrowRight')), 'Mar 2026: Headcount 45');
        check('C2 the left arrow goes back', await b.evaluate(arrow('ArrowLeft')), 'Feb 2026: Headcount 22');
        check('C3 End goes to the last, and cannot go past it', [await b.evaluate(arrow('End')), await b.evaluate(arrow('ArrowRight'))], ['Apr 2026: Headcount 10', 'Apr 2026: Headcount 10']);
        const idBefore = (await b.evaluate(state)).id;
        await b.evaluate('document.documentElement.setAttribute("data-bs-theme", "dark"); return 1;'); await sleep(400);
        check('C4 the theme button\'s change redraws the chart in the dark colours', await b.evaluate(`${CHART} return [c.id, c.data.datasets[0].backgroundColor];`), [(await b.evaluate(state)).id, PALETTE.dark[0]]);
        check('C5 it really is a new chart', (await b.evaluate(state)).id !== idBefore, true);
        await b.evaluate('document.documentElement.setAttribute("data-bs-theme", "light"); return 1;'); await sleep(300);
        check('C6 and back to the light colours', await b.evaluate(`${CHART} return c.data.datasets[0].backgroundColor;`), PALETTE.light[0]);
        await b.evaluate(click('line')); await sleep(200);
        check('C7 the PDF link carries the chart type, as the page shows it', await b.evaluate('return new URL(document.getElementById("pdf").href).searchParams.get("chart");'), 'line');
        check('C7b the PDF form carries the chart type and the dates as fields', await b.evaluate('var f = new FormData(document.getElementById("pdfform")); return [f.get("chart"), f.get("from")];'), ['line', '2026-01-01']);
        check('C7c ... and no hide[] fields while nothing is switched off', await b.evaluate("return document.querySelectorAll('#pdfform input[name=\"hide[]\"]').length;"), 0);

        console.log('D. Words are words');
        await b.goto(`${base}/p?s=split`);
        check('D1 a type name holding markup is shown as those words and nothing ran', await b.evaluate('return [window.__pwn === undefined, document.querySelectorAll("#attendance-report-legend img").length, document.querySelectorAll("#attendance-report-legend button")[1].textContent];'), [true, 0, '<img src=x onerror="window.__pwn=1">']);

        console.log('E. An empty period, and JavaScript off');
        await b.goto(`${base}/p?s=empty`);
        check('E1 no records: nothing is drawn, the sentence says why, and no type can be chosen', await b.evaluate('return [document.getElementById("attendance-report-chartbox").hidden, document.getElementById("attendance-report-fallback").textContent, document.querySelectorAll("[data-chart-type]:not(:disabled)").length];'),
            [true, 'There are no attendance records between 1 Jan 2031 and 31 Jan 2031.', 0]);
        await b.send('Emulation.setScriptExecutionDisabled', { value: true });
        await b.goto(`${base}/p?s=month`);
        await b.send('Emulation.setScriptExecutionDisabled', { value: false });
        check('E2 JavaScript off: the table is all there, the fallback sentence shows and the chart box stays shut', await b.evaluate('return [document.getElementById("attendance-report-table").textContent, !document.getElementById("attendance-report-fallback").hidden, document.getElementById("attendance-report-chartbox").hidden];'),
            ['Jan 2026: 13Feb 2026: 22Mar 2026: 45Apr 2026: 10', true, true]);

        console.log('F. Everything the browser asked for is the portal\'s own');
        const outside = b.urls.filter((u) => !(u.startsWith(base + '/') || u.startsWith('data:') || u.startsWith('about:') || u.startsWith('blob:')));
        check('F1 every address asked for (all recorded, not searched for in text) is this portal', outside, []);
        check('F2 the chart script and the page script were each fetched from the portal', [served.includes('/assets/vendor/chartjs/chart-4.6.3.umd.min.js'), served.includes('/assets/js/attendance-report.js')], [true, true]);
        check('F3 no uncaught error, no console error and no page-rule violation in the whole run', b.errors, []);
    } finally {
        await stop();
    }
    console.log(`\n${passed + failed} checks: ${passed} passed, ${failed} failed.`);
    process.exit(failed === 0 ? 0 : 1);
}
main().catch((e) => { console.error(`REFUSED: ${e.message}`); process.exit(2); });
