/**
 * After an upgrade, a browser draws the new pages with the new stylesheet (#1249).
 *
 * Path: tools/asset-cache-busting-selftest.mjs
 *
 * WHY THIS EXISTS. The fault is entirely in the browser: the portal's service
 * worker answers a stylesheet's address from its own store first, so a file
 * that changed under the same address is served stale. Nothing that reads page
 * source can see it. This drives a real Chromium-family browser through an
 * upgrade, starting from the REAL worker a pilot installation had (read out of
 * git, commit f9858d79) and ending on the real sw.js of this checkout:
 *
 *   A. premise: with the old worker installed, a CHANGED stylesheet at the OLD
 *      address is served stale (the fault is real in this browser).
 *   B. the same stylesheet at its fingerprinted address is fresh on the very
 *      first page load, while the old worker is still the one in charge.
 *   C. the new worker installs, names its store after its fingerprint, and
 *      deletes the old store.
 *   D. offline, a kept page still gets its stylesheet, including at a
 *      fingerprinted address that was never fetched (the stored plain copy).
 *
 * WHAT IT CANNOT DO. The pages are fixtures, not the portal's, so it says
 * nothing about whether a given page prints fingerprinted addresses (that is
 * tools/audit-checks/check_assets_versioned.py).
 *
 * Needs a Chromium-family browser, node with a global WebSocket, and git with
 * commit f9858d79 present. REFUSES (exit 2) without them; it never skips.
 *
 *   node tools/asset-cache-busting-selftest.mjs
 *
 * Package: WebMS-Intra / self-tests
 * Copyright: All Rights Reserved -- MWBM Partners Ltd
 */

import { spawn, spawnSync } from 'node:child_process';
import { createServer } from 'node:http';
import { mkdtemp, rm } from 'node:fs/promises';
import { existsSync, readFileSync } from 'node:fs';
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
const OLD_COMMIT = 'f9858d79';

let passed = 0;
let failed = 0;
function check(name, ok, detail = '') {
    if (ok === true) { passed += 1; console.log(`  ✓ ${name}`); }
    else { failed += 1; console.log(`  ✗ ${name}`); console.log(`      ${detail}`); }
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

class Browser {
    constructor(ws) {
        this.ws = ws;
        this.next = 1;
        this.replies = new EventTarget();
        this.session = null;
        this.errors = [];
        ws.addEventListener('message', (event) => {
            const msg = JSON.parse(event.data);
            if (msg.method === 'Runtime.exceptionThrown') {
                const d = msg.params?.exceptionDetails ?? {};
                this.errors.push(`uncaught: ${d.exception?.description ?? d.text ?? 'unknown'}`);
                return;
            }
            // An answer is handed to whoever is listening for its number. Nothing
            // is looked up by a name from the message and then called.
            if (Number.isInteger(msg.id) === true) {
                this.replies.dispatchEvent(new CustomEvent(`reply:${msg.id}`, { detail: msg }));
            }
        });
    }

    send(method, params = {}, useSession = true) {
        const id = this.next;
        this.next += 1;
        const frame = { id, method, params };
        if (useSession === true && this.session !== null) {
            frame.sessionId = this.session;
        }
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

    /** Run an expression (which may be a promise) and hand back its value. */
    async evaluate(expression) {
        const result = await this.send('Runtime.evaluate', {
            expression: `(async function(){${expression}})().then(function(v){ return JSON.stringify(v); })`,
            returnByValue: true,
            awaitPromise: true,
        });
        if (result.exceptionDetails !== undefined) {
            throw new Error(`page threw: ${result.exceptionDetails.text} ${
                result.exceptionDetails.exception?.description ?? ''}`);
        }
        return JSON.parse(result.result.value ?? 'null');
    }

    /** Ask until the answer is truthy, through reloads (a page being replaced
        throws "context destroyed", which is simply "not yet"). A poll is a
        premise; a sleep is a hope (#735). */
    async waitFor(expression, ms) {
        const until = Date.now() + ms;
        let last = null;
        while (Date.now() < until) {
            try {
                last = await this.evaluate(expression);
                if (last) { return last; }
            } catch { /* page in the middle of loading */ }
            await sleep(100);
        }
        return last;
    }
}


function refuse(why) { console.error(`REFUSED: ${why}`); process.exit(2); }

async function main() {
    if (typeof WebSocket === 'undefined') { refuse(`this node (${process.version}) has no global WebSocket.`); }
    const browserPath = BROWSERS.find((p) => existsSync(p) === true);
    if (browserPath === undefined) { refuse('no Chromium-family browser found. Set CHROME_PATH.'); }
    const git = spawnSync('git', ['-C', ROOT, 'show', `${OLD_COMMIT}:web/public_html/sw.js`], { encoding: 'utf8' });
    if (git.status !== 0) { refuse(`git cannot read sw.js at ${OLD_COMMIT} (a shallow clone needs: git fetch --depth=1 origin ${OLD_COMMIT}).`); }
    const oldWorker = git.stdout;
    const newWorker = readFileSync(path.join(ROOT, 'web', 'public_html', 'sw.js'), 'utf8');

    /* One server whose answers change when the "upgrade" happens. */
    let upgraded = false;
    let down = false;
    const RED = 'body { color: rgb(255, 0, 0); }';
    const BLUE = 'body { color: rgb(0, 0, 255); }';
    const page = (css, worker) => `<!doctype html><html><head><meta charset="utf-8"><link rel="stylesheet" href="${css}"></head>`
        + `<body><p id="marker">page</p>`
        + (worker === null ? '' : `<script>navigator.serviceWorker.register('${worker}', { scope: '/' });</script>`)
        + `</body></html>`;
    const CSS = '/assets/css/portal.css';
    const server = createServer((request, answer) => {
        if (down === true) { request.socket.destroy(); return; }
        const url = new URL(request.url, 'http://x');
        const send = (status, type, body, headers = {}) => {
            answer.writeHead(status, { 'Content-Type': type, ...headers });
            answer.end(body);
        };
        const html = (body) => send(200, 'text/html; charset=utf-8', body, { 'X-Offline-Copy': 'allow' });
        switch (url.pathname) {
            case '/sw.js': return send(200, 'text/javascript', upgraded ? newWorker : oldWorker, { 'Cache-Control': 'no-cache' });
            // Kept by the browser's own cache for an hour, as shared hosting often sends.
            case CSS: return send(200, 'text/css', upgraded ? BLUE : RED, { 'Cache-Control': 'max-age=3600' });
            case '/assets/js/portal.js': return send(200, 'text/javascript', ';');
            case '/assets/images/logo.svg': case '/assets/images/avatar-placeholder.svg':
                return send(200, 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
            case '/manifest.json': return send(200, 'application/json', '{}');
            case '/offline/': return html(page(CSS, null));
            case '/before': return html(page(CSS, '/sw.js'));
            case '/bare': return html(page(CSS, null));
            case '/fingerprinted': return html(page(CSS + '?v=bbbbbbbbbbbb', null));
            case '/never-asked': return html(page(CSS + '?v=cccccccccccc', null));
            case '/after': return html(page(CSS + '?v=bbbbbbbbbbbb', '/sw.js?v=0123456789ab'));
            default: return send(404, 'text/plain', 'not found');
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const base = `http://127.0.0.1:${server.address().port}`;

    const work = await mkdtemp(path.join(tmpdir(), 'asset-cache-busting-'));
    const child = spawn(browserPath, [
        '--headless=new', '--remote-debugging-port=0', `--user-data-dir=${path.join(work, 'profile')}`,
        '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--no-sandbox',
    ], { stdio: ['ignore', 'ignore', 'pipe'] });
    let said = '';
    child.stderr.on('data', (chunk) => { if (said.length < 200000) { said += chunk; } });
    const stop = async () => {
        const ended = new Promise((resolve) => { child.once('exit', resolve); setTimeout(resolve, 5000); });
        try { child.kill('SIGTERM'); } catch { /* already gone */ }
        await ended;
        try { server.close(); } catch { /* already closed */ }
        for (let i = 0; i < 20; i += 1) {
            try { await rm(work, { recursive: true, force: true }); return; } catch { await sleep(250); }
        }
        console.log(`NOTE: could not remove ${work}. Please delete it by hand.`);
    };

    try {
        let wsUrl = null;
        for (let i = 0; i < 200 && wsUrl === null; i += 1) {
            const found = /DevTools listening on (ws:\/\/127\.0\.0\.1:\d+\/\S+)\s/.exec(said);
            if (found !== null) { wsUrl = found[1]; } else { await sleep(100); }
        }
        if (wsUrl === null) { throw new Error(`the browser never opened its debugging port (${browserPath})`); }
        const socket = new WebSocket(wsUrl);
        await new Promise((resolve, reject) => {
            socket.addEventListener('open', resolve);
            socket.addEventListener('error', () => reject(new Error('could not attach to the browser')));
        });
        const browser = new Browser(socket);
        const target = await browser.send('Target.createTarget', { url: 'about:blank' }, false);
        const attached = await browser.send('Target.attachToTarget', { targetId: target.targetId, flatten: true }, false);
        browser.session = attached.sessionId;
        await browser.send('Page.enable');
        await browser.send('Runtime.enable');

        /* Load a page and answer the colour its stylesheet gave it. */
        const colourOf = async (where) => {
            await browser.send('Page.navigate', { url: base + where });
            return browser.waitFor(`return location.pathname === ${JSON.stringify(where)} && document.readyState === 'complete'
                && document.getElementById('marker') !== null ? getComputedStyle(document.body).color : null;`, 15000);
        };

        console.log('A. The fault, with the worker a pilot installation has today');
        await colourOf('/before');
        const oldReady = await browser.waitFor(`if (navigator.serviceWorker.controller === null) { return false; }
            var c = await caches.open('portal-v3'); return (await c.match(${JSON.stringify(CSS)})) !== undefined;`, 20000);
        check('A1 premise: the old worker is in charge and has stored portal.css', oldReady === true, JSON.stringify(oldReady));
        if (oldReady !== true) { throw new Error('the old worker never took over, so nothing below would test anything'); }
        check('A2 premise: before the upgrade the stylesheet is red', (await colourOf('/bare')) === 'rgb(255, 0, 0)');
        upgraded = true;
        const stale = await colourOf('/bare');
        check('A3 after the upgrade, the same address still draws the page red: it is served stale', stale === 'rgb(255, 0, 0)', JSON.stringify(stale));

        console.log('B. The fingerprinted address');
        const fresh = await colourOf('/fingerprinted');
        const stillOld = await browser.evaluate(`var r = await navigator.serviceWorker.getRegistration(); return r.active.scriptURL;`);
        check('B1 premise: the old worker is still the one in charge', stillOld === base + '/sw.js', JSON.stringify(stillOld));
        check('B2 the first load that asks for the fingerprinted address is blue', fresh === 'rgb(0, 0, 255)', JSON.stringify(fresh));

        console.log('C. The new worker takes over');
        await colourOf('/after');
        const stores = await browser.waitFor(`var k = await caches.keys();
            return k.length === 1 && k[0] === 'portal-a-0123456789ab' ? k : null;`, 30000);
        check('C1 the only store left is the one named after the fingerprint; portal-v3 is gone', stores !== null,
            JSON.stringify(await browser.evaluate('return await caches.keys();')));
        const precached = await browser.waitFor(`var c = await caches.open('portal-a-0123456789ab');
            var r = await c.match(${JSON.stringify(CSS)}); return r === undefined ? null : await r.text();`, 15000);
        check('C2 the file stored at install is the new one, although the browser may keep the old one for an hour', precached === BLUE, JSON.stringify(precached));

        console.log('D. Offline');
        check('D1 premise: online, the page with the fingerprinted address is blue', (await colourOf('/after')) === 'rgb(0, 0, 255)');
        await browser.waitFor(`var c = await caches.open('portal-a-0123456789ab');
            return (await c.match('/after')) !== undefined && (await c.match(${JSON.stringify(CSS + '?v=bbbbbbbbbbbb')})) !== undefined;`, 15000);
        await colourOf('/never-asked');
        await browser.waitFor(`var c = await caches.open('portal-a-0123456789ab'); return (await c.match('/never-asked')) !== undefined;`, 15000);
        /* Drop the stored copy of that one fingerprint, so only the plain copy from install is left. */
        await browser.evaluate(`var c = await caches.open('portal-a-0123456789ab');
            await c.delete(${JSON.stringify(CSS + '?v=cccccccccccc')}); return true;`);
        down = true;
        const offline = await colourOf('/after');
        check('D2 with the server gone, the kept page is drawn with its stylesheet', offline === 'rgb(0, 0, 255)', JSON.stringify(offline));
        const other = await colourOf('/never-asked');
        check('D3 with the server gone, a fingerprint that is not stored is answered by the stored plain copy', other === 'rgb(0, 0, 255)', JSON.stringify(other));
    } finally {
        await stop();
    }

    console.log(`\n${passed + failed} checks: ${passed} passed, ${failed} failed.`);
    process.exit(failed === 0 && passed > 0 ? 0 : 1);
}

main().catch((error) => refuse(error.message));
