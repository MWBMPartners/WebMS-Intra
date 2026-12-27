/**
 * Stay signed in, in ONE real browser that has the portal's own service worker installed (D-286, D-289).
 *
 * Path: tools/stay-signed-in-browser-driver.mjs
 *
 * WHY IT EXISTS. Once /sw.js controls a page, real Chrome re-fetches every page the member opens and the
 * request reaches the server as Sec-Fetch-Dest: empty with Sec-Fetch-Mode: navigate (not "document").
 * A first visit in a brand-new profile never shows that, so a restore that only accepted "document"
 * worked in every test and never on a real site (the independent check, finding 1). This script keeps
 * ONE browser process alive (cookies are kept in memory, not read back from disk), and:
 *   1. is handed the kept cookie (the test server's /__stay_cookie address),
 *   2. opens /account (restore, and the page registers the worker), waits until the worker controls a page,
 *   3. says AGE_NOW and waits for the test to age the row ten days, then
 *   4. drops the session cookie (a closed browser keeps no session) and opens /account again, now through
 *      the worker, and reports what happened.
 * It is started by section M of tools/stay-signed-in-selftest.php, which reads the server's own note of what
 * the browser sent and the database. Not meant to be run by hand.
 *
 * Usage: node tools/stay-signed-in-browser-driver.mjs <base address> <kept cookie> <flag file> <chrome path>
 * Prints lines beginning "AGE_NOW" and "RESULT {json}". Needs node 22 (a built-in WebSocket) and a Chromium browser.
 */
import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import process from 'node:process';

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

async function main() {
    const [base, cookie, flag, chrome] = process.argv.slice(2);
    if (typeof WebSocket === 'undefined' || !chrome || !existsSync(chrome)) { console.error('REFUSED: needs node 22 and a browser'); process.exit(2); }
    const work = await mkdtemp(path.join(tmpdir(), 'ssi-driver-'));
    const args = ['--headless=new', '--remote-debugging-port=0', `--user-data-dir=${path.join(work, 'profile')}`, '--no-first-run', '--no-default-browser-check', '--disable-gpu'];
    if (process.getuid?.() === 0 || process.env.CHROME_NO_SANDBOX === '1') { args.push('--no-sandbox'); }
    const proc = spawn(chrome, args, { stdio: ['ignore', 'ignore', 'pipe'] });
    let said = '';
    proc.stderr.on('data', (c) => { if (said.length < 200000) { said += c; } });
    let code = 0;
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
        await b.send('Page.enable'); await b.send('Runtime.enable'); await b.send('Network.enable');

        await b.goto(`${base}/__stay_cookie?v=${cookie}`);
        await b.goto(`${base}/account`);                       // the restore; the page registers /sw.js
        const ready = await b.evaluate('if (!("serviceWorker" in navigator)) { return false; } var r = await Promise.race([navigator.serviceWorker.ready.then(function (x) { return !!x.active; }), new Promise(function (y) { setTimeout(function () { y(false); }, 8000); })]); return r;');
        await b.goto(`${base}/account`);                       // a second page: the worker takes control of it
        for (let i = 0; i < 30; i += 1) {
            if ((await b.evaluate('return navigator.serviceWorker.controller !== null;')) === true) { break; }
            await b.goto(`${base}/account`);
        }
        const regError = await b.evaluate('try { await navigator.serviceWorker.register("/sw.js", { scope: "/" }); return "ok"; } catch (e) { return String(e); }');
        const controlled = await b.evaluate('return navigator.serviceWorker.controller !== null;');
        console.log('AGE_NOW');
        for (let i = 0; i < 300 && !existsSync(flag); i += 1) { await sleep(100); }
        // A closed browser keeps no session: drop every cookie except the kept sign-in.
        const all = (await b.send('Network.getAllCookies')).cookies;
        for (const c of all) {
            if (c.name !== 'portal_ss') { await b.send('Network.deleteCookies', { name: c.name, domain: c.domain, path: c.path }); }
        }
        const kept = (await b.send('Network.getAllCookies')).cookies.map((c) => c.name).sort();
        await b.goto(`${base}/account`);
        const after = await b.evaluate('return { path: location.pathname, usernameBox: document.querySelector(\'input[name="username"]\') !== null, text: document.body.textContent.indexOf("Browsers that stay signed in") !== -1 };');
        console.log('RESULT ' + JSON.stringify({ workerActive: ready, regError, controlled, cookiesBeforeLastOpen: kept, ...after }));
    } catch (e) {
        console.log('RESULT ' + JSON.stringify({ error: String(e && e.message ? e.message : e) }));
        code = 1;
    } finally {
        const ended = new Promise((r) => { proc.once('exit', r); setTimeout(r, 5000); });
        try { proc.kill('SIGTERM'); } catch { /* gone */ }
        await ended;
        for (let i = 0; i < 20; i += 1) { try { await rm(work, { recursive: true, force: true }); break; } catch { await sleep(250); } }
    }
    process.exit(code);
}
main();
