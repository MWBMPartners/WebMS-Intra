/**
 * One pop-up at a time on a phone, and the welcome tour only on the dashboard.
 *
 * Path: tools/first-visit-overlays-selftest.mjs
 *
 * WHY THIS EXISTS
 * ---------------
 * A new member's first page on a phone showed the cookie notice, the welcome
 * tour and the "Install app" prompt at once, and the tour (which describes the
 * dashboard) opened on whatever page they landed on. All three decisions are
 * made in the browser, so only a browser can check them.
 *
 * WHAT IT DOES
 * ------------
 * Serves the REAL portal-tour.js and pwa-install.js into fixture pages at
 * 390 px wide, with a stand-in for the tours endpoint, and fires the
 * `beforeinstallprompt` event itself (headless browsers do not).
 *
 * WHAT IT CANNOT DO: it is not a real portal page, so it says nothing about
 * the cookie banner's own script or whether a real browser would offer to
 * install; and Safari never fires the event at all.
 *
 * HOW TO RUN IT:  node tools/first-visit-overlays-selftest.mjs
 * Needs a Chromium-family browser and a node with a global WebSocket, like
 * tools/csrf-carriers-selftest.mjs, whose DevTools handling this follows.
 *
 * Package: WebMS-Intra / self-tests
 * Author: MWBM Partners Ltd (t/a MWservices)
 * Copyright: All Rights Reserved -- MWBM Partners Ltd
 * Version: 1.0.0
 */

import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { readFile, mkdtemp, rm } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

const BROWSERS = [
    process.env.CHROME_PATH,
    '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/Applications/Chromium.app/Contents/MacOS/Chromium',
    '/usr/bin/google-chrome',
    '/usr/bin/google-chrome-stable',
    '/usr/bin/chromium',
    '/usr/bin/chromium-browser',
    '/snap/bin/chromium',
].filter((p) => typeof p === 'string' && p !== '');

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ASSETS = path.join(ROOT, 'web', 'public_html', 'assets', 'js');

let passed = 0;
let failed = 0;
function check(name, got, want) {
    if (JSON.stringify(got) === JSON.stringify(want)) {
        passed += 1;
        console.log(`  ✓ ${name}`);
    } else {
        failed += 1;
        console.log(`  ✗ ${name}\n      wanted: ${JSON.stringify(want)}\n      got:    ${JSON.stringify(got)}`);
    }
}

let tourOn = true;
const TOUR = { success: true, data: { tourID: 1, tourKey: 'welcome', title: 'Welcome',
    steps: [{ title: 'Hello', body: 'This is your dashboard.' }] } };

function page(dashboard, banner) {
    return `<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><title>fixture</title>
<style>.d-none{display:none !important}</style></head>
<body data-portal-authenticated="1">
${dashboard ? '<section class="portal-dashboard-hero">Dashboard</section>' : '<h1>Directory</h1>'}
${banner ? '<aside id="portal-cookie-banner">Cookies</aside>' : ''}
<aside id="portal-install-prompt" class="d-none">
  <button type="button" data-portal-install="accept">Install</button>
  <button type="button" data-portal-install="dismiss">Not now</button>
</aside>
<script>window.Portal = { url: function (p) { return '/' + p; } };</script>
<script src="/portal-tour.js" defer></script>
<script src="/pwa-install.js" defer></script>
</body></html>`;
}

class Browser {
    constructor(ws) {
        this.ws = ws; this.next = 1; this.replies = new EventTarget(); this.session = null;
        // An answer is handed to whoever is listening for its number. Nothing
        // is looked up by a name from the message and then called.
        ws.addEventListener('message', (event) => {
            const msg = JSON.parse(event.data);
            if (Number.isInteger(msg.id) === true) {
                this.replies.dispatchEvent(new CustomEvent(`reply:${msg.id}`, { detail: msg }));
            }
        });
    }

    send(method, params = {}, useSession = true) {
        const id = this.next; this.next += 1;
        const frame = { id, method, params };
        if (useSession === true && this.session !== null) { frame.sessionId = this.session; }
        return new Promise((resolve, reject) => {
            const name = `reply:${id}`;
            const answered = (event) => {
                clearTimeout(timer);
                const msg = event.detail;
                if (msg.error !== undefined) { reject(new Error(`${method}: ${msg.error.message}`)); } else { resolve(msg.result); }
            };
            const timer = setTimeout(() => {
                this.replies.removeEventListener(name, answered);
                reject(new Error(`${method}: no answer within 20s`));
            }, 20000);
            this.replies.addEventListener(name, answered, { once: true });
            this.ws.send(JSON.stringify(frame));
        });
    }

    async evaluate(expression) {
        const result = await this.send('Runtime.evaluate', {
            expression: `JSON.stringify((function(){${expression}})())`, returnByValue: true,
        });
        if (result.exceptionDetails !== undefined) {
            throw new Error(`page threw: ${result.exceptionDetails.text}`);
        }
        return JSON.parse(result.result.value);
    }

    async goto(url) {
        await this.send('Page.navigate', { url });
        for (let i = 0; i < 100; i += 1) {
            const ready = await this.evaluate(
                'return (document.readyState === "complete" && window.Portal !== undefined && window.Portal.Tour !== undefined) ? 1 : 0;'
            ).catch(() => 0);
            if (ready === 1) { return; }
            await new Promise((r) => setTimeout(r, 100));
        }
        throw new Error(`${url}: the scripts never loaded`);
    }
}

const wait = (ms) => new Promise((r) => setTimeout(r, ms));
/* What is on the screen: which of the three is showing. */
const SHOWING = `
    var out = [];
    if (document.getElementById('portal-cookie-banner') !== null) { out.push('cookies'); }
    if (document.querySelector('.portal-tour-overlay') !== null) { out.push('tour'); }
    if (document.getElementById('portal-install-prompt').classList.contains('d-none') === false) { out.push('install'); }
    return out;
`;
const OFFER = `
    var e = new Event('beforeinstallprompt', { cancelable: true });
    e.prompt = function () {}; e.userChoice = Promise.resolve();
    window.dispatchEvent(e); return 1;
`;

async function main() {
    if (typeof WebSocket === 'undefined') {
        console.error(`REFUSED: this node (${process.version}) has no global WebSocket.`);
        process.exit(2);
    }
    const browserPath = BROWSERS.find((p) => existsSync(p) === true);
    if (browserPath === undefined) {
        console.error('REFUSED: no Chromium-family browser found. Set CHROME_PATH to one.');
        process.exit(2);
    }
    console.log(`Browser: ${browserPath}`);

    const work = await mkdtemp(path.join(tmpdir(), 'first-visit-'));
    const server = createServer(async (request, answer) => {
        const url = new URL(request.url, 'http://x');
        if (url.pathname === '/api/tours/active') {
            answer.writeHead(200, { 'Content-Type': 'application/json' });
            answer.end(JSON.stringify(tourOn ? TOUR : { success: true, data: null }));
            return;
        }
        if (url.pathname === '/api/tours/complete') {
            answer.writeHead(200, { 'Content-Type': 'application/json' }).end('{}');
            return;
        }
        if (url.pathname === '/portal-tour.js' || url.pathname === '/pwa-install.js') {
            answer.writeHead(200, { 'Content-Type': 'text/javascript' });
            answer.end(await readFile(path.join(ASSETS, path.basename(url.pathname))));
            return;
        }
        answer.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        answer.end(page(url.pathname === '/dashboard', url.searchParams.get('banner') === '1'));
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const base = `http://127.0.0.1:${server.address().port}`;
    const profile = path.join(work, 'profile');
    const child = spawn(browserPath, ['--headless=new', '--remote-debugging-port=0',
        `--user-data-dir=${profile}`, '--no-first-run', '--no-default-browser-check', '--disable-gpu'],
    { stdio: ['ignore', 'ignore', 'pipe'] });
    // The browser prints its own debugging address when it is ready. Reading it
    // from there means nothing read out of a file decides where this connects.
    let said = '';
    child.stderr.on('data', (chunk) => { if (said.length < 200000) { said += chunk; } });

    let code = 0;
    try {
        let wsUrl = null;
        for (let i = 0; i < 200 && wsUrl === null; i += 1) {
            const found = /DevTools listening on (ws:\/\/127\.0\.0\.1:\d+\/\S+)/.exec(said);
            if (found !== null) { wsUrl = found[1]; } else { await wait(100); }
        }
        if (wsUrl === null) { throw new Error('the browser never opened its debugging port'); }
        const socket = new WebSocket(wsUrl);
        await new Promise((resolve, reject) => {
            socket.addEventListener('open', resolve);
            socket.addEventListener('error', () => reject(new Error('could not attach')));
        });
        const b = new Browser(socket);
        const target = await b.send('Target.createTarget', { url: 'about:blank' }, false);
        b.session = (await b.send('Target.attachToTarget', { targetId: target.targetId, flatten: true }, false)).sessionId;
        await b.send('Page.enable');
        await b.send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });

        console.log('A. A first visit, on the dashboard, cookie notice not answered');
        await b.goto(`${base}/dashboard?banner=1`);
        await b.evaluate(OFFER);
        await wait(1500);
        check('A1 only the cookie notice is showing', await b.evaluate(SHOWING), ['cookies']);
        await b.evaluate('document.getElementById("portal-cookie-banner").remove(); return 1;');
        await wait(1500);
        check('A2 once it is answered, only the tour', await b.evaluate(SHOWING), ['tour']);
        await b.evaluate('document.querySelector("[data-tour-skip]").click(); return 1;');
        await wait(1500);
        check('A3 and the install prompt is not offered on a first visit', await b.evaluate(SHOWING), []);

        console.log('B. A page that is not the dashboard');
        await b.goto(`${base}/directory`);
        await wait(1500);
        check('B1 the welcome tour does not open there', await b.evaluate(SHOWING), []);

        console.log('C. A later visit');
        await b.evaluate('window.sessionStorage.clear(); return 1;');
        await b.goto(`${base}/dashboard`);
        await b.evaluate(OFFER);
        await wait(1800);
        check('C1 the tour is showing and the install prompt waits for it', await b.evaluate(SHOWING), ['tour']);
        await b.evaluate('document.querySelector("[data-tour-skip]").click(); return 1;');
        await wait(1500);
        check('C2 the install prompt appears once the tour has gone', await b.evaluate(SHOWING), ['install']);

        console.log('D. A later visit with nothing else to show');
        tourOn = false;
        await b.goto(`${base}/directory`);
        await b.evaluate(OFFER);
        await wait(1500);
        check('D1 the install prompt is offered', await b.evaluate(SHOWING), ['install']);
    } catch (e) {
        console.error(`REFUSED: ${e.message}`);
        code = 2;
    } finally {
        const ended = new Promise((resolve) => { child.once('exit', resolve); setTimeout(resolve, 5000); });
        try { child.kill('SIGTERM'); } catch { /* already gone */ }
        await ended;
        server.close();
        for (let i = 0; i < 20; i += 1) {
            try { await rm(work, { recursive: true, force: true }); break; } catch { await wait(250); }
        }
    }
    if (code !== 0) { process.exit(code); }
    console.log(`\n${failed === 0 ? 'PASS' : 'FAIL'} — ${passed} passed, ${failed} failed`);
    process.exit(failed === 0 ? 0 : 1);
}

main();
