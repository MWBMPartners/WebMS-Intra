/**
 * The attendance record page's first headcount label, driven in a REAL browser.
 *
 * Path: tools/attendance-label-browser-selftest.mjs
 *
 * The page's own inline script is cut out of web/_apps/attendance/record.php and run in
 * a fixture that copies the card's markup (the page needs a database and a sign-in, which
 * a browser test should not). Same technique as tools/form-keep-browser-selftest.mjs.
 *
 * PROVES: one row reads "Total"; adding a row puts "Adults" back; removing back to one
 * reads "Total" again; a label the person typed is never touched; a row that carries no
 * automatic marker (a saved, copied or sent-back label) is never touched; the running
 * total still adds up; no console error. Also that the page really prints the marker
 * and the dark-mode-safe bar classes (text checks on the source).
 * CANNOT SHOW: the other three ways the page draws the card (they carry no marker by
 * design, checked as text only).
 * Run: CHROME_PATH=/usr/bin/google-chrome CHROME_NO_SANDBOX=1 node tools/attendance-label-browser-selftest.mjs
 */
import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { readFile, mkdtemp, rm } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

const BROWSERS = [process.env.CHROME_PATH, '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', '/usr/bin/google-chrome', '/usr/bin/google-chrome-stable',
    '/usr/bin/chromium', '/usr/bin/chromium-browser', '/snap/bin/chromium'].filter((p) => typeof p === 'string' && p !== '');
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PAGE = path.join(ROOT, 'web', '_apps', 'attendance', 'record.php');

let passed = 0;
let failed = 0;
function check(name, got, want) {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { passed += 1; console.log(`  ✓ ${name}`); }
    else { failed += 1; console.log(`  ✗ ${name}\n      wanted: ${JSON.stringify(want)}\n      got:    ${JSON.stringify(got)}`); }
}

function row(label, auto, removable) {
    return `<div class="row g-2 mb-2 count-row"><div class="col-6"><input type="text" name="groups[]" value="${label}"${auto ? ` data-auto-label="${label}"` : ''} required></div>`
        + `<div class="col-4"><input type="number" name="counts[]" class="count-input" min="0" required></div>`
        + `<div class="col-2">${removable ? '<button type="button" class="remove-row">x</button>' : ''}</div></div>`;
}
// The page's script also reads the service type box and the Notes box with its hint (the "Other needs Notes" rule),
// so the made-up page carries them exactly as record.php writes them (S4 below checks the page still does).
const TYPE_AND_NOTES = `<select name="serviceTypeID" id="serviceTypeID" required><option value="">- select -</option><option value="1">Sabbath School</option><option value="2" data-needs-note="1">Other</option></select>
<label for="notes">Notes <small id="notesHint">(optional)</small></label><input type="text" name="notes" id="notes">`;
function fixture(rowsHtml, script) {
    return `<!doctype html><html><head><meta charset="utf-8"><title>f</title></head><body><form>${TYPE_AND_NOTES}
<button type="button" id="addCountRow">Add Group</button><div id="countRows">${rowsHtml}</div>
<span id="totalHeadcount">0</span></form><script>${script}</script></body></html>`;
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

const LABELS = 'return Array.prototype.map.call(document.querySelectorAll("input[name=\\"groups[]\\"]"), function(i){return i.value;});';
const ADD = 'document.getElementById("addCountRow").click();';
const TYPE_FIRST = 'var i = document.querySelector("input[name=\\"groups[]\\"]"); i.value = "Members"; i.dispatchEvent(new Event("input", {bubbles:true}));';

async function main() {
    if (typeof WebSocket === 'undefined') { console.error('REFUSED: no global WebSocket in this node.'); process.exit(2); }
    const browserPath = BROWSERS.find((p) => existsSync(p));
    if (browserPath === undefined) { console.error('REFUSED: no Chromium-family browser found. Set CHROME_PATH.'); process.exit(2); }

    const source = await readFile(PAGE, 'utf8');
    const m = /<script nonce="<\?php[^>]*\?>">([\s\S]*?)<\/script>/.exec(source);
    if (m === null) { console.error('REFUSED: could not find the inline script in record.php.'); process.exit(2); }
    const script = m[1];

    // Text checks on the page source.
    check('S1 the new-session first row carries the automatic marker', /data-auto-label="<\?php echo htmlspecialchars\(\$group/.test(source), true);
    check('S2 the running-total bar no longer uses the light-only bg-light', /bg-light[^"]*"[^>]*>\s*<strong>Total Headcount/.test(source), false);
    check('S4 the page still has the three elements the made-up page copies (type box, Notes box, its hint)', ['id="serviceTypeID"', 'id="notes"', 'id="notesHint"', 'data-needs-note="1"'].map((x) => source.includes(x)), [true, true, true, true]);
    check('S3 the bar uses theme-aware classes', source.includes('bg-body-secondary text-body'), true);

    const work = await mkdtemp(path.join(tmpdir(), 'att-label-'));
    const pages = {
        '/new': fixture(row('Adults', true, false) + row('Children', false, true) + row('Visitors', false, true), script),
        '/single': fixture(row('Adults', true, false), script),
        '/saved': fixture(row('Adults', false, false), script),
    };
    const server = createServer((req, res) => {
        const u = new URL(req.url, 'http://x');
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }); res.end(pages[u.pathname] ?? '<!doctype html>');
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    const base = `http://127.0.0.1:${server.address().port}`;
    const args = ['--headless=new', '--remote-debugging-port=0', `--user-data-dir=${path.join(work, 'profile')}`, '--no-first-run', '--no-default-browser-check', '--disable-gpu'];
    if (process.getuid?.() === 0 || process.env.CHROME_NO_SANDBOX === '1') { args.push('--no-sandbox'); }
    const proc = spawn(browserPath, args, { stdio: ['ignore', 'ignore', 'pipe'] });
    let said = '';
    proc.stderr.on('data', (c) => { if (said.length < 200000) { said += c; } });
    const stop = async () => {
        const ended = new Promise((r) => { proc.once('exit', r); setTimeout(r, 5000); });
        try { proc.kill('SIGTERM'); } catch { /* gone */ }
        await ended; try { server.close(); } catch { /* closed */ }
        for (let i = 0; i < 20; i += 1) { try { await rm(work, { recursive: true, force: true }); return; } catch { await sleep(250); } }
    };
    try {
        let wsUrl = null;
        for (let i = 0; i < 200 && wsUrl === null; i += 1) {
            const mm = /DevTools listening on (ws:\/\/127\.0\.0\.1:\d+\/\S+)\s/.exec(said);
            if (mm) { wsUrl = mm[1]; } else { await sleep(100); }
        }
        if (wsUrl === null) { throw new Error('the browser never opened its debugging port'); }
        const socket = new WebSocket(wsUrl);
        await new Promise((res, rej) => { socket.addEventListener('open', res); socket.addEventListener('error', () => rej(new Error('could not attach'))); });
        const b = new Browser(socket);
        const t = await b.send('Target.createTarget', { url: 'about:blank' }, false);
        b.session = (await b.send('Target.attachToTarget', { targetId: t.targetId, flatten: true }, false)).sessionId;
        await b.send('Page.enable'); await b.send('Runtime.enable');

        console.log('A. Default three rows');
        await b.goto(`${base}/new`);
        check('A1 starts as Adults, Children, Visitors', await b.evaluate(LABELS), ['Adults', 'Children', 'Visitors']);
        await b.evaluate('document.querySelectorAll(".remove-row")[1].click();');
        check('A2 down to two rows: still Adults', (await b.evaluate(LABELS))[0], 'Adults');
        await b.evaluate('document.querySelector(".remove-row").click();');
        check('A3 down to one row: Total', await b.evaluate(LABELS), ['Total']);
        await b.evaluate(ADD);
        check('A4 add a row: back to Adults', (await b.evaluate(LABELS))[0], 'Adults');
        await b.evaluate('document.querySelector(".remove-row").click();');
        check('A5 remove it again: Total', await b.evaluate(LABELS), ['Total']);
        await b.evaluate('var c = document.querySelector(".count-input"); c.value = "42"; c.dispatchEvent(new Event("input", {bubbles:true}));');
        check('A6 the running total still adds up', await b.evaluate('return document.getElementById("totalHeadcount").textContent;'), '42');

        console.log('B. A single row from the start');
        await b.goto(`${base}/single`);
        check('B1 one row from the start reads Total at once', await b.evaluate(LABELS), ['Total']);

        console.log('C. A label the person typed is theirs');
        await b.goto(`${base}/new`);
        await b.evaluate(TYPE_FIRST);
        await b.evaluate('document.querySelectorAll(".remove-row")[1].click(); document.querySelector(".remove-row").click();');
        check('C1 typed label survives going to one row', await b.evaluate(LABELS), ['Members']);
        await b.evaluate(ADD);
        check('C2 and survives adding a row', (await b.evaluate(LABELS))[0], 'Members');

        console.log('D. A saved / copied / sent-back label carries no marker');
        await b.goto(`${base}/saved`);
        check('D1 a lone saved "Adults" stays Adults', await b.evaluate(LABELS), ['Adults']);
        await b.evaluate(ADD);
        check('D2 adding a row changes nothing', (await b.evaluate(LABELS))[0], 'Adults');

        console.log('E. "Other" makes Notes required (the same script)');
        await b.goto(`${base}/new`);
        check('E1 starts optional', await b.evaluate('return [document.getElementById("notes").required, document.getElementById("notesHint").textContent];'), [false, '(optional)']);
        await b.evaluate('var s = document.getElementById("serviceTypeID"); s.value = "2"; s.dispatchEvent(new Event("change", {bubbles:true}));');
        check('E2 choosing Other makes Notes required and says so', await b.evaluate('return [document.getElementById("notes").required, document.getElementById("notesHint").textContent];'), [true, '(required)']);
        await b.evaluate('var s = document.getElementById("serviceTypeID"); s.value = "1"; s.dispatchEvent(new Event("change", {bubbles:true}));');
        check('E3 choosing another type makes it optional again', await b.evaluate('return document.getElementById("notes").required;'), false);

        check('Z not one uncaught exception or console error', b.errors, []);
    } finally {
        await stop();
    }
    console.log(`\n${passed + failed} checks: ${passed} passed, ${failed} failed.`);
    process.exit(failed === 0 ? 0 : 1);
}
main().catch((e) => { console.error(`REFUSED: ${e.message}`); process.exit(2); });
