/**
 * The attendance record page, as the REAL page prints it, driven in a REAL browser (B-6; D-295).
 *
 * Path: tools/attendance-record-browser-selftest.mjs
 *
 * This file does not start the page itself: the page needs a database and a sign-in. The
 * PHP side, tools/attendance-record-browser-selftest.php, builds a made-up organisation,
 * signs an administrator in, saves the HTML the real record page sends, and then starts
 * this file with ATT_RECORD_HTML (that saved page) and ATT_RECORD_IDS (the numbers of the
 * made-up types). So the markup and the script under test are the page's own, not a copy.
 * Only the page's outside <script src> files are left out (they are the portal's menus,
 * not this form), and the browser is not given the page's security header.
 *
 * PROVES: choosing a service type with classes shows its class boxes and hides the three
 * starter rows; choosing another type brings the starters back and hides the boxes; a
 * class counted by who shows its three boxes; the running total adds the boxes of the
 * chosen type only; what was typed in a box is still there after going to another type and
 * back; a box of an unchosen type is disabled (a browser does not send it); one starter row
 * left reads "Total"; choosing "Other" makes Notes required and says so; no console error.
 * CANNOT SHOW: the server's own refusals (tools/attendance-classes-recording-selftest.php),
 * or a layout (the page's look is not judged here).
 * Run: php tools/attendance-record-browser-selftest.php (needs SELFTEST_DB_NAME etc.);
 *      CHROME_PATH=/usr/bin/google-chrome CHROME_NO_SANDBOX=1 is honoured.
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

const HTML_FILE = process.env.ATT_RECORD_HTML ?? '';
let IDS = {};
try { IDS = JSON.parse(process.env.ATT_RECORD_IDS ?? '{}'); } catch { IDS = {}; }

let passed = 0;
let failed = 0;
function check(name, got, want) {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { passed += 1; console.log(`  ✓ ${name}`); }
    else { failed += 1; console.log(`  ✗ ${name}\n      wanted: ${JSON.stringify(want)}\n      got:    ${JSON.stringify(got)}`); }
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

const ADD_ROW = 'document.getElementById("addCountRow").click();';

const setType = (id) => `var s = document.getElementById("serviceTypeID"); s.value = "${id}"; s.dispatchEvent(new Event("change", {bubbles:true}));`;
const typeInto = (name, v) => `var e = document.querySelector('[name="${name}"]'); e.value = "${v}"; e.dispatchEvent(new Event("input", {bubbles:true}));`;
const SHOWN = 'return Array.prototype.map.call(document.querySelectorAll(".class-panel"), function(p){return [p.getAttribute("data-class-panel"), p.classList.contains("d-none") === false];}).filter(function(x){return x[1];}).map(function(x){return x[0];});';
const STARTERS = 'return Array.prototype.map.call(document.querySelectorAll("[data-default-row]"), function(r){return r.classList.contains("d-none") === false && r.querySelector("input").disabled === false;});';
const TOTAL = 'return document.getElementById("totalHeadcount").textContent;';
const LABELS = 'return Array.prototype.map.call(document.querySelectorAll("input[name=\\"groups[]\\"]"), function(i){return i.value;});';
const sendable = (n) => `return document.querySelector('[name="${n}"]').disabled === false;`;

async function main() {
    if (typeof WebSocket === 'undefined') { console.error('REFUSED: no global WebSocket in this node.'); process.exit(2); }
    const browserPath = BROWSERS.find((p) => existsSync(p));
    if (browserPath === undefined) { console.error('REFUSED: no Chromium-family browser found. Set CHROME_PATH.'); process.exit(2); }
    if (HTML_FILE === '' || !existsSync(HTML_FILE)) { console.error('REFUSED: ATT_RECORD_HTML names no saved page; run tools/attendance-record-browser-selftest.php.'); process.exit(2); }
    for (const k of ['ss', 'primary', 'kinder', 'plain', 'other']) {
        if (!Number.isInteger(IDS[k])) { console.error(`REFUSED: ATT_RECORD_IDS lacks "${k}".`); process.exit(2); }
    }
    let html = await readFile(HTML_FILE, 'utf8');
    check('S1 the saved page is the real record form (has the form, the panels and the script)',
        ['id="serviceTypeID"', 'data-class-panel="' + IDS.ss + '"', 'data-default-row="1"', 'id="totalHeadcount"', 'applyPanel'].map((x) => html.includes(x)), [true, true, true, true, true]);
    // Repeated until nothing changes, so no tag can be rebuilt from two halves.
    for (let before = ''; before !== html;) {
        before = html;
        html = html.replace(/<script\b[^>]*\bsrc=[^>]*><\/script>/gi, '');
    }

    const work = await mkdtemp(path.join(tmpdir(), 'att-record-'));
    const server = createServer((req, res) => { res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }); res.end(html); });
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

        const SS = IDS.ss; const PRIMARY = IDS.primary; const KINDER = IDS.kinder;
        console.log('A. Nothing chosen: the starter rows');
        await b.goto(`${base}/`);
        check('A1 no class boxes are showing', await b.evaluate(SHOWN), []);
        check('A2 the three starter rows are showing and live', await b.evaluate(STARTERS), [true, true, true]);
        check('A3 every class box is disabled, so none would be sent', await b.evaluate('return Array.prototype.every.call(document.querySelectorAll(".class-panel input"), function(i){return i.disabled;});'), true);

        console.log('B. A service type with classes');
        await b.evaluate(setType(SS));
        check('B1 its panel shows and no other', await b.evaluate(SHOWN), [String(SS)]);
        check('B2 the starter rows are hidden and switched off', await b.evaluate(STARTERS), [false, false, false]);
        check('B3 a class box is live; one of a class counted by who has three live boxes', [
            await b.evaluate(sendable(`classCount[${PRIMARY}]`)),
            await b.evaluate(sendable(`classWho[${KINDER}][members]`)),
            await b.evaluate(sendable(`classWho[${KINDER}][leaders]`)),
            await b.evaluate(sendable(`classWho[${KINDER}][helpers]`)),
        ], [true, true, true, true]);
        await b.evaluate(typeInto(`classCount[${PRIMARY}]`, '11'));
        await b.evaluate(typeInto(`classWho[${KINDER}][members]`, '4'));
        await b.evaluate(typeInto(`classWho[${KINDER}][leaders]`, '5'));
        await b.evaluate(typeInto(`classWho[${KINDER}][helpers]`, '6'));
        check('B4 the running total adds the boxes (11+4+5+6)', await b.evaluate(TOTAL), '26');

        console.log('C. Changing the type and coming back');
        await b.evaluate(setType(IDS.plain));
        check('C1 the panel goes and the starter rows return', [await b.evaluate(SHOWN), await b.evaluate(STARTERS)], [[], [true, true, true]]);
        check('C2 the class boxes are not counted or sent any more (total back to 0)', [await b.evaluate(TOTAL), await b.evaluate(sendable(`classCount[${PRIMARY}]`))], ['0', false]);
        await b.evaluate(typeInto('counts[]', '9'));
        check('C3 a starter row counts again', await b.evaluate(TOTAL), '9');
        await b.evaluate(setType(SS));
        check('C4 coming back, what was typed in the boxes is still there', [
            await b.evaluate(`return document.querySelector('[name="classCount[${PRIMARY}]"]').value;`),
            await b.evaluate(`return document.querySelector('[name="classWho[${KINDER}][helpers]"]').value;`),
        ], ['11', '6']);
        check('C5 and the total is the boxes again (the hidden starter row is not added)', await b.evaluate(TOTAL), '26');

        console.log('D. The single row still reads Total');
        await b.goto(`${base}/`);
        await b.evaluate(setType(IDS.plain));
        check('D1 three starter rows: the first reads Adults', (await b.evaluate(LABELS))[0], 'Adults');
        await b.evaluate('document.querySelectorAll(".remove-row")[1].click(); document.querySelector(".remove-row").click();');
        check('D2 one row left: Total', await b.evaluate(LABELS), ['Total']);
        await b.evaluate(ADD_ROW);
        check('D3 adding a row puts Adults back', (await b.evaluate(LABELS))[0], 'Adults');

        console.log('E. "Other" makes Notes required');
        await b.goto(`${base}/`);
        check('E1 starts optional', await b.evaluate('return [document.getElementById("notes").required, document.getElementById("notesHint").textContent];'), [false, '(optional)']);
        await b.evaluate(setType(IDS.other));
        check('E2 Other: Notes required and says so', await b.evaluate('return [document.getElementById("notes").required, document.getElementById("notesHint").textContent];'), [true, '(required)']);
        await b.evaluate(setType(SS));
        check('E3 a service with classes: optional again, and its boxes show', [await b.evaluate('return document.getElementById("notes").required;'), await b.evaluate(SHOWN)], [false, [String(SS)]]);

        check('Z not one uncaught exception or console error', b.errors, []);
    } finally {
        await stop();
    }
    console.log(`\n${passed + failed} checks: ${passed} passed, ${failed} failed.`);
    process.exit(failed === 0 ? 0 : 1);
}
main().catch((e) => { console.error(`REFUSED: ${e.message}`); process.exit(2); });
