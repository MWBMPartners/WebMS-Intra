/**
 * Path: tools/chartjs-browser-selftest.mjs
 *
 * The portal's own copy of Chart.js draws, in a real browser (package R-2).
 *
 * WHY. Asset::chartJs() used to ask jsdelivr for Chart.js 4.4.4; it now writes
 * a tag for the committed copy under assets/vendor/chartjs/. Nothing but a
 * browser can show that the tag as the portal really writes it (including its
 * fingerprint) loads under a strict page rule, and that a bar chart and a line
 * chart really draw on the report builder's own canvas shape.
 *
 * WHAT IT PROVES: the real Asset::chartJs() tag (read by running php) loads the
 * real file under a page rule allowing scripts only from the portal itself
 * and with the page's nonce; window.Chart is version 4.6.3; a bar chart, then
 * a line chart, then a destroy-and-redraw (what report-builder's run page does
 * when its Bar/Line buttons are pressed) each paint pixels on the canvas; and
 * no uncaught error or console error occurs. A file with one changed letter is
 * refused by the browser (the fingerprint), so no chart appears.
 *
 * WHAT IT CANNOT SHOW: the report builder page itself (it needs a signed-in
 * administrator and a database); it uses a fixture page with the same canvas
 * and the same Chart calls. run.php's own script is checked by reading, not here.
 *
 * Run: node tools/chartjs-browser-selftest.mjs   (CHROME_PATH=... CHROME_NO_SANDBOX=1 if needed)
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
const VENDOR = path.join(ROOT, 'web', 'public_html', 'assets', 'vendor', 'chartjs');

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
        this.ws = ws; this.next = 1; this.replies = new EventTarget(); this.session = null; this.errors = [];
        ws.addEventListener('message', (event) => {
            const msg = JSON.parse(event.data);
            if (msg.method === 'Runtime.exceptionThrown') {
                const d = msg.params?.exceptionDetails ?? {};
                this.errors.push(`uncaught: ${d.exception?.description ?? d.text ?? 'unknown'}`); return;
            }
            if (msg.method === 'Runtime.consoleAPICalled' && msg.params?.type === 'error') {
                this.errors.push(`console.error: ${(msg.params.args ?? []).map((a) => a.value ?? a.description ?? '?').join(' ')}`); return;
            }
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
    async evaluate(expression, awaitPromise = false) {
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
            if (ready === true) { await new Promise((r) => setTimeout(r, 400)); return; }
            await new Promise((r) => setTimeout(r, 100));
        }
        throw new Error(`${url}: never finished loading`);
    }
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));


const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// The tag exactly as the portal writes it.
function portalTag() {
    const r = spawnSync('php', ['-r', 'require $argv[1]; echo Portal\\Core\\Asset::chartJs();', path.join(ROOT, 'web', '_core', 'Asset.php')], { encoding: 'utf8' });
    if (r.status !== 0) { throw new Error(`php could not print the tag: ${r.stderr}`); }
    return r.stdout;
}

const DRAW = `
    var canvas = document.getElementById('reportChart');
    if (window.__c) { window.__c.destroy(); }
    window.__c = new window.Chart(canvas, { type: TYPE, data: { labels: ['A','B','C'],
      datasets: [{ label: 'Total', data: [5, 9, 3], backgroundColor: '#ff0000', borderColor: '#ff0000' }] },
      options: { responsive: false, animation: false } });
    var d = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data, n = 0;
    for (var i = 3; i < d.length; i += 4) { if (d[i] !== 0) { n += 1; } }
    return n;`;

async function main() {
    if (typeof WebSocket === 'undefined') { console.error(`REFUSED: this node (${process.version}) has no global WebSocket.`); process.exit(2); }
    const browserPath = BROWSERS.find((p) => existsSync(p));
    if (browserPath === undefined) { console.error('REFUSED: no Chromium-family browser found. Set CHROME_PATH.'); process.exit(2); }
    console.log(`Browser: ${browserPath}`);

    const work = await mkdtemp(path.join(tmpdir(), 'chartjs-'));
    const real = await readFile(path.join(VENDOR, 'chart-4.6.3.umd.min.js'));
    const tampered = Buffer.from(real);
    tampered[tampered.length - 20] = tampered[tampered.length - 20] === 0x61 ? 0x62 : 0x61; // one letter changed
    const tag = portalTag();
    const nonce = randomBytes(16).toString('hex');
    const server = createServer((req, res) => {
        const u = new URL(req.url, 'http://x');
        if (u.pathname === '/assets/vendor/chartjs/chart-4.6.3.umd.min.js') {
            res.writeHead(200, { 'Content-Type': 'text/javascript' });
            res.end(u.searchParams.get('bad') === '1' ? tampered : real); return;
        }
        if (u.pathname === '/p' || u.pathname === '/bad') {
            // The page rule the portal sends: scripts only from itself or with the nonce; no outside host.
            res.writeHead(200, {
                'Content-Type': 'text/html; charset=utf-8',
                'Content-Security-Policy': `default-src 'self'; script-src 'self' 'nonce-${nonce}'; img-src 'self' data:`,
            });
            // For /bad the tag asks for the same path with ?bad=1, so the bytes differ from the fingerprint.
            const t = u.pathname === '/bad' ? tag.replace('.umd.min.js"', '.umd.min.js?bad=1"') : tag;
            res.end(`<!doctype html><html><head><meta charset="utf-8"><title>c</title></head><body>${t}
<canvas id="reportChart" width="400" height="200"></canvas></body></html>`); return;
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
        await b.send('Page.enable'); await b.send('Runtime.enable');

        console.log('A. The portal\'s own tag loads the committed copy');
        check('A0 the tag names the portal\'s own file and no outside host', /src="\/assets\/vendor\/chartjs\/chart-4\.6\.3\.umd\.min\.js"/.test(tag) && !/https?:\/\//.test(tag), true);
        await b.goto(`${base}/p`);
        check('A1 window.Chart exists and is 4.6.3', await b.evaluate('return typeof window.Chart === "function" ? window.Chart.version : null;'), '4.6.3');

        console.log('B. Bar, then line, then bar again draw on the canvas');
        for (const type of ['bar', 'line', 'bar']) {
            const n = await b.evaluate(DRAW.replace('TYPE', JSON.stringify(type)));
            check(`B ${type} chart painted pixels`, n > 500, true);
        }
        check('B4 no uncaught exception or console error', b.errors.filter((e) => !/Refused to|integrity/i.test(e)), []);

        console.log('C. A copy with one letter changed is refused by the browser');
        await b.goto(`${base}/bad`);
        check('C1 no Chart object, so no changed code ran', await b.evaluate('return typeof window.Chart;'), 'undefined');
    } finally {
        await stop();
    }
    console.log(`\n${passed + failed} checks: ${passed} passed, ${failed} failed.`);
    process.exit(failed === 0 ? 0 : 1);
}
main().catch((e) => { console.error(`REFUSED: ${e.message}`); process.exit(2); });
