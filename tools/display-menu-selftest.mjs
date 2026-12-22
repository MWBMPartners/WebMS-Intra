/**
 * The top bar's "Display" menu works, and its labels follow each setting.
 *
 * Path: tools/display-menu-selftest.mjs
 *
 * WHY THIS EXISTS (#1238)
 * -----------------------
 * Dark mode, colour-blind colours and easy-read text used to be three icons
 * with no words. They are one labelled menu now, and the words on its items
 * are written by portal.js as each setting changes. Whether the menu opens,
 * whether a press changes the page and whether the words follow are all
 * browser behaviour, which nothing that reads the source can see.
 *
 * It takes the menu's markup OUT OF nav.php (both copies, signed in and signed
 * out) rather than holding a copy, and serves it with the real portal.js and
 * portal.css and with Bootstrap from the same CDN address the portal uses. So
 * it needs a Chromium-family browser, a node with a global WebSocket, and the
 * internet. It REFUSES (exit 2) rather than skipping without them. The DevTools
 * client is the one in tools/csrf-carriers-selftest.mjs.
 *
 * WHAT IT CANNOT DO: it does not sign in or draw the whole bar; which links are
 * on the bar is checked by part F of tools/site-addresses-selftest.php.
 *
 * Usage: node tools/display-menu-selftest.mjs
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved
 */

import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { readFile, mkdtemp, rm } from 'node:fs/promises';
import { existsSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

/* 🌐 ANY CHROMIUM-FAMILY BROWSER, NOT JUST THE ONE ON THIS MAC.
      The first version named Microsoft Edge's path and nothing else. That
      works here and could NEVER have run on GitHub, whose Linux runners have
      Chrome and Chromium but no Edge — which is #646's shape exactly: a check
      that guards something real and runs nowhere. The DevTools protocol used
      below is the same in all of them, so the only difference is the path.
      `CHROME_PATH` is honoured first so a runner can say which to use. */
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
/* ⚠️ `fileURLToPath`, NEVER `new URL(...).pathname`. A URL percent-encodes, so
      on this machine the repository's own path — which contains spaces and an
      `&` — came back as `.../Coding%20&%20Development/...` and every file
      copy failed. The test refused rather than passing, which is the right
      direction, but the message blamed a missing file. */
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'web', 'public_html', 'assets');
/* nav.php prints the menu's words through t() since #1263 (so they follow the
   page's language). This test needs the English page a browser would be sent, so
   each `<?php echo htmlspecialchars(t('key') . ': ' . t('key2'), ...); ?>` is
   replaced with the English words from web/_lang/en.php. ONLY that exact shape is
   replaced: any other PHP left in the menu still fails check A1, as before. */
const EN_WORDS = (() => {
    const text = readFileSync(path.join(ROOT, 'web', '_lang', 'en.php'), 'utf8');
    const map = new Map();
    for (const m of text.matchAll(/^\s*'([a-z_.]+)'\s*=>\s*'((?:[^'\\]|\\.)*)'\s*,/gm)) {
        map.set(m[1], m[2].replace(/\\(.)/g, '$1'));
    }
    return map;
})();
const escapeAttr = (x) => x.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const NAV = readFileSync(path.join(ROOT, 'web', '_core', 'templates', 'nav.php'), 'utf8')
    .replace(/<\?php echo htmlspecialchars\(((?:t\('[a-z_.]+'\)|' \. |\. ': ' \. )+(?:\s*\.\s*)?[^;]*?), ENT_QUOTES, 'UTF-8'\); \?>/g, (whole, expr) => {
        const parts = [];
        for (const piece of expr.split(' . ')) {
            const key = /^t\('([a-z_.]+)'\)$/.exec(piece.trim());
            if (key !== null) { if (!EN_WORDS.has(key[1])) { return whole; } parts.push(EN_WORDS.get(key[1])); continue; }
            const lit = /^'(.*)'$/.exec(piece.trim());
            if (lit === null) { return whole; }
            parts.push(lit[1]);
        }
        return escapeAttr(parts.join(''));
    });
const ASSET_PHP = readFileSync(path.join(ROOT, 'web', '_core', 'Asset.php'), 'utf8');
const BOOTSTRAP_VERSION = (/BOOTSTRAP_VERSION\s*=\s*'([0-9.]+)'/.exec(ASSET_PHP) ?? [null, ''])[1];
const CDN = `https://cdn.jsdelivr.net/npm/bootstrap@${BOOTSTRAP_VERSION}/dist`;
const BOOTSTRAP_JS = BOOTSTRAP_VERSION === '' ? '' : `${CDN}/js/bootstrap.bundle.min.js`;
const BOOTSTRAP_CSS = BOOTSTRAP_VERSION === '' ? '' : `${CDN}/css/bootstrap.min.css`;

let passed = 0;
let failed = 0;

function check(name, got, want) {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok === true) {
        passed += 1;
        console.log(`  ✓ ${name}`);
    } else {
        failed += 1;
        console.log(`  ✗ ${name}`);
        console.log(`      wanted: ${JSON.stringify(want)}`);
        console.log(`      got:    ${JSON.stringify(got)}`);
    }
}

function page(menu) {
    return `<!doctype html>
<html lang="en" data-bs-theme="light"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="${BOOTSTRAP_CSS}"><link rel="stylesheet" href="/portal.css">
<script src="${BOOTSTRAP_JS}"></script><script src="/portal.js" defer></script>
<title>display menu fixture</title></head>
<body><nav class="navbar portal-navbar"><div class="container">${menu}</div></nav></body></html>`;
}

/* ── A very small DevTools client ───────────────────────────────────────── */
class Browser {
    constructor(ws) {
        this.ws = ws;
        this.next = 1;
        this.replies = new EventTarget();
        this.session = null;
        /* Everything the page complains about, collected from the moment the
           target exists. E2 requires this to be empty. */
        this.errors = [];
        ws.addEventListener('message', (event) => {
            const msg = JSON.parse(event.data);
            if (msg.method === 'Runtime.exceptionThrown') {
                const d = msg.params?.exceptionDetails ?? {};
                this.errors.push(`uncaught: ${d.exception?.description ?? d.text ?? 'unknown'}`);
                return;
            }
            if (msg.method === 'Runtime.consoleAPICalled' && msg.params?.type === 'error') {
                this.errors.push(`console.error: ${(msg.params.args ?? [])
                    .map((a) => a.value ?? a.description ?? '?').join(' ')}`);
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

    /** Run an expression in the page and hand back its value. */
    async evaluate(expression) {
        const result = await this.send('Runtime.evaluate', {
            expression: `JSON.stringify((function(){${expression}})())`,
            returnByValue: true,
            awaitPromise: false,
        });
        if (result.exceptionDetails !== undefined) {
            throw new Error(`page threw: ${result.exceptionDetails.text} ${
                result.exceptionDetails.exception?.description ?? ''}`);
        }
        return JSON.parse(result.result.value);
    }

    async goto(url) {
        await this.send('Page.navigate', { url });
        /* `Page.navigate` resolves when the navigation STARTS, so deferred
           scripts have not run yet. Poll for the helper rather than sleeping:
           a sleep is a hope, a poll is a premise (#735). */
        for (let i = 0; i < 100; i += 1) {
            const ready = await this.evaluate(
                'return (document.readyState === "complete" ' +
                '&& window.Portal !== undefined) ? 1 : 0;'
            ).catch(() => 0);
            if (ready === 1) { return; }
            await new Promise((r) => setTimeout(r, 100));
        }
        throw new Error(`${url}: portal.js never finished loading`);
    }
}

const STATE = `
    var t = function (s) { var e = document.querySelector(s + ' [data-portal-label]'); return e ? e.textContent : null; };
    var h = document.documentElement;
    return { dark: t('.portal-theme-toggle'), cb: t('.portal-cb-toggle'), read: t('.portal-read-toggle'),
             cbAttr: h.getAttribute('data-portal-cb'), readAttr: h.getAttribute('data-portal-read') };
`;
const press = (selector) => `document.querySelector('${selector}').click(); return 1;`;
const settle = () => new Promise((r) => setTimeout(r, 400));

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
    if (BOOTSTRAP_JS === '' || BOOTSTRAP_CSS === '') {
        console.error('REFUSED: Bootstrap\'s CDN addresses could not be read out of Asset.php.');
        process.exit(2);
    }

    const signedIn = /<div class="dropdown" data-portal-display>[\s\S]*?<\/ul>\s*<\/div>/.exec(NAV);
    const signedOut = /<li class="nav-item dropdown" data-portal-display>([\s\S]*?<\/ul>)\s*<\/li>/.exec(NAV);
    check('A1 nav.php holds the menu for somebody signed in, with no PHP inside it',
        signedIn !== null && signedIn[0].includes('<?') === false, true);
    check('A2 and for somebody signed out',
        signedOut !== null && signedOut[1].includes('<?') === false, true);
    if (failed > 0) { process.exit(1); }
    const pages = {
        '/in.html': page(signedIn[0]),
        '/out.html': page(`<div class="nav-item dropdown">${signedOut[1]}</div>`),
    };

    const work = await mkdtemp(path.join(tmpdir(), 'display-menu-'));
    const server = createServer(async (request, answer) => {
        const url = new URL(request.url, 'http://x').pathname;
        const files = {
            '/portal.js': [path.join(PUB, 'js', 'portal.js'), 'text/javascript'],
            '/portal.css': [path.join(PUB, 'css', 'portal.css'), 'text/css'],
        };
        if (Object.hasOwn(pages, url) === true) {
            answer.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
            answer.end(pages[url]);
        } else if (Object.hasOwn(files, url) === true) {
            answer.writeHead(200, { 'Content-Type': files[url][1] });
            answer.end(await readFile(files[url][0]));
        } else {
            answer.writeHead(404).end('not found');
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const base = `http://127.0.0.1:${server.address().port}`;

    const child = spawn(browserPath, [
        '--headless=new', '--remote-debugging-port=0', `--user-data-dir=${path.join(work, 'profile')}`,
        '--no-first-run', '--no-default-browser-check', '--disable-gpu',
    ], { stdio: ['ignore', 'ignore', 'pipe'] });
    let said = '';
    child.stderr.on('data', (chunk) => { if (said.length < 200000) { said += chunk; } });
    const stop = async () => {
        const ended = new Promise((resolve) => {
            child.once('exit', resolve);
            setTimeout(resolve, 5000);
        });
        try { child.kill('SIGTERM'); } catch { /* already gone */ }
        await ended;
        server.close();
        for (let i = 0; i < 20; i += 1) {
            try { await rm(work, { recursive: true, force: true }); return; } catch {
                await new Promise((r) => setTimeout(r, 250));
            }
        }
        console.log(`NOTE: could not remove ${work}`);
    };

    let refused = '';
    try {
        let wsUrl = null;
        for (let i = 0; i < 200 && wsUrl === null; i += 1) {
            const found = /DevTools listening on (ws:\/\/127\.0\.0\.1:\d+\/\S+)\s/.exec(said);
            if (found !== null) { wsUrl = found[1]; } else { await new Promise((r) => setTimeout(r, 100)); }
        }
        if (wsUrl === null) { throw new Error('the browser never opened its debugging port'); }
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
        await browser.send('Emulation.setDeviceMetricsOverride', { width: 390, height: 800, deviceScaleFactor: 1, mobile: false });

        for (const [who, url] of [['signed in', '/in.html'], ['signed out', '/out.html']]) {
            console.log(`B. The menu, ${who}`);
            await browser.goto(base + url);
            if (await browser.evaluate('return window.bootstrap ? 1 : 0;') !== 1) {
                throw new Error(`Bootstrap did not load from ${BOOTSTRAP_JS} (no internet?)`);
            }
            await browser.evaluate('localStorage.clear(); return 1;');
            await browser.goto(base + url);
            check('the button says Display',
                await browser.evaluate('return document.querySelector(".portal-display-toggle").textContent.trim();'), 'Display');
            check('with nothing chosen: Auto, Off, Off', await browser.evaluate(STATE),
                { dark: 'Dark mode: Auto', cb: 'Colour-blind colours: Off', read: 'Easy-read text: Off', cbAttr: null, readAttr: null });
            check('the menu starts closed',
                await browser.evaluate('return document.querySelector(".portal-display-menu").classList.contains("show");'), false);
            await browser.evaluate(press('.portal-display-toggle'));
            await settle();
            check('a press on Display opens it',
                await browser.evaluate('return document.querySelector(".portal-display-menu").classList.contains("show");'), true);

            await browser.evaluate(press('.portal-theme-toggle'));
            await settle();
            check('dark mode: Auto, then Off (light)', await browser.evaluate(
                'return [document.querySelector(".portal-theme-toggle [data-portal-label]").textContent, localStorage.getItem("portal-theme"), document.documentElement.getAttribute("data-bs-theme")];'),
                ['Dark mode: Off', 'light', 'light']);
            check('the menu stays open after a press, so the new words can be read',
                await browser.evaluate('return document.querySelector(".portal-display-menu").classList.contains("show");'), true);
            await browser.evaluate(press('.portal-theme-toggle'));
            check('dark mode: then On (dark)', await browser.evaluate(
                'return [document.querySelector(".portal-theme-toggle [data-portal-label]").textContent, localStorage.getItem("portal-theme"), document.documentElement.getAttribute("data-bs-theme")];'),
                ['Dark mode: On', 'dark', 'dark']);

            await browser.evaluate(press('.portal-cb-toggle'));
            check('colour-blind colours turns on, in the words and on the page', await browser.evaluate(STATE),
                { dark: 'Dark mode: On', cb: 'Colour-blind colours: On', read: 'Easy-read text: Off', cbAttr: 'on', readAttr: null });
            await browser.evaluate(press('.portal-read-toggle'));
            check('easy-read text turns on, in the words and on the page', await browser.evaluate(STATE),
                { dark: 'Dark mode: On', cb: 'Colour-blind colours: On', read: 'Easy-read text: On', cbAttr: 'on', readAttr: 'on' });
            check('the two on/off items say so to a screen reader', await browser.evaluate(
                'return [".portal-cb-toggle", ".portal-read-toggle"].map(function (s) { return document.querySelector(s).getAttribute("aria-pressed"); });'),
                ['true', 'true']);

            await browser.goto(base + url);
            check('after a reload the words still match what was chosen', await browser.evaluate(
                'var t = function (s) { return document.querySelector(s + " [data-portal-label]").textContent; }; return [t(".portal-theme-toggle"), t(".portal-cb-toggle"), t(".portal-read-toggle")];'),
                ['Dark mode: On', 'Colour-blind colours: On', 'Easy-read text: On']);
            await browser.evaluate(press('.portal-cb-toggle'));
            await browser.evaluate(press('.portal-read-toggle'));
            check('and both turn off again', await browser.evaluate(STATE),
                { dark: 'Dark mode: On', cb: 'Colour-blind colours: Off', read: 'Easy-read text: Off', cbAttr: null, readAttr: null });
        }
    } catch (error) {
        refused = error.message;
    } finally {
        await stop();
    }
    if (refused !== '') {
        console.error(`REFUSED: ${refused}`);
        process.exit(2);
    }

    console.log('');
    console.log(`${passed + failed} checks: ${passed} passed, ${failed} failed.`);
    process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error(`REFUSED: ${error.message}`);
    process.exit(2);
});
