/**
 * -----------------------------------------------------------------------------
 * File:        tools/column-widths-browser-selftest.mjs
 * Description: Drives web/public_html/assets/js/portal-columns.js (column widths
 *              a person can change, #1300) in a real browser, with the portal's
 *              real stylesheet: mouse, touch and keyboard, what is remembered,
 *              phones, print, rows added later, and real tables.
 * Package:     Portal\Tools
 * Author:      MWBM Partners Ltd (t/a MWservices)
 * Copyright:   2026-present MWBM Partners Ltd (t/a MWservices) - All Rights Reserved
 * Version:     1.0.0
 * -----------------------------------------------------------------------------
 *
 * WHAT IT CANNOT SHOW: a real page (the fixtures are the shapes the portal's
 * lists are written in), how it looks, a screen reader, or any browser that is
 * not Chromium.
 *
 * WHAT IT NEEDS: node with a global WebSocket, php, a Chromium-family browser
 * and the internet (Bootstrap). It REFUSES (exit 2) without them.
 * COLUMN_SELFTEST_ASSETS may name another copy of web/public_html/assets, to
 * plant a fault in.
 *
 * Usage:  node tools/column-widths-browser-selftest.mjs
 */

import { spawn, execFileSync } from 'node:child_process';
import { createServer } from 'node:http';
import { readFile, mkdtemp, rm } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

/* 🌐 Any Chromium-family browser; the same list as csrf-carriers-selftest.mjs,
      for the same reason (GitHub's Linux runners have no Edge). */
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

/* ⚠️ `fileURLToPath`, never `new URL(...).pathname`: this repository's path
      holds spaces and an `&`, which a URL percent-encodes. */
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ASSETS = process.env.COLUMN_SELFTEST_ASSETS
    ?? path.join(ROOT, 'web', 'public_html', 'assets');
const ASSET_PHP = path.join(ROOT, 'web', '_core', 'Asset.php');

/* The stylesheet addresses and integrity hashes are READ from Asset.php, so
   this test loads exactly what a visitor's browser loads and cannot drift
   from it. They are built by concatenation there, so they are taken out by
   asking PHP's own reflection rather than by searching the text. */
function cdnSheets() {
    const code = 'require $argv[1]; $r = new ReflectionClass(\\Portal\\Core\\Asset::class);'
        + ' echo json_encode(['
        + ' [$r->getConstant("CDN_BOOTSTRAP_CSS"), $r->getConstant("BOOTSTRAP_CSS_INTEGRITY")],'
        + ' [$r->getConstant("CDN_FONTAWESOME_CSS"), $r->getConstant("FONTAWESOME_CSS_INTEGRITY")],'
        + ' [$r->getConstant("CDN_BOOTSTRAP_JS"), $r->getConstant("BOOTSTRAP_JS_INTEGRITY")]]);';
    return JSON.parse(execFileSync('php', ['-r', code, ASSET_PHP], { encoding: 'utf8' }));
}

class Browser {
    constructor(ws) {
        this.ws = ws;
        this.next = 1;
        this.replies = new EventTarget();
        this.session = null;
        ws.addEventListener('message', (event) => {
            const msg = JSON.parse(event.data);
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
                reject(new Error(`${method}: no answer within 30s`));
            }, 30000);
            this.replies.addEventListener(name, answered, { once: true });
            this.ws.send(JSON.stringify(frame));
        });
    }

    async evaluate(expression) {
        const result = await this.send('Runtime.evaluate', {
            expression: `(async function(){${expression}})().then(JSON.stringify)`,
            returnByValue: true,
            awaitPromise: true,
        });
        if (result.exceptionDetails !== undefined) {
            throw new Error(`page threw: ${result.exceptionDetails.text} ${
                result.exceptionDetails.exception?.description ?? ''}`);
        }
        return JSON.parse(result.result.value);
    }
}

/* One list in the markup the pages write: a heading row, data rows, buttons last. */
const HEADS = ['Date', 'Service type', 'Event', 'Headcount', 'Recorder', 'Actions'];
const COLS = [2, 3, 2, 2, 1, 2];
function row(extra = '') {
    const cells = ['<strong>Thanksgivingservice 26 Dec</strong>', '<span class="badge bg-secondary">Youth / Young Adult</span>',
        'Joint-Worship Service', '13', 'Lance Manasse',
        '<button class="btn btn-sm btn-outline-primary">Edit</button>'];
    // A row with a full-width extra under it wraps, as the portal's pages write it.
    return `<div class="portal-data-row${extra === '' ? '' : ' flex-wrap'}">${cells.map((c, i) => `<div class="col-12 col-md-${COLS[i]}">${c}</div>`).join('')}${extra}</div>`;
}
function list(id, extraAttr = '', heads = HEADS, headClass = 'portal-data-row portal-data-header d-none d-md-flex') {
    return `<div class="portal-data-list mb-3" id="${id}" ${extraAttr}>
<div class="${headClass}">${heads.map((h, i) => `<div class="col-md-${COLS[i]}">${h}</div>`).join('')}</div>
<div class="portal-data-row"><div class="col-12"><em>A group heading</em></div></div>
${row()}${row('<div class="col-12 small">A note under the row</div>')}
<form method="post"><input type="hidden" name="a">${row()}</form>
<div class="portal-data-row total"><div class="col-12 col-md-7" data-portal-col-span="3">Total</div><div class="col-12 col-md-2">13</div><div class="col-md-1"></div><div class="col-md-2"></div></div>
</div>`;
}
const TABLE = `<table class="table" id="tbl"><thead><tr><th>Name</th><th>Organisation</th><th>Role</th></tr></thead>
<tbody><tr><td>Margaret</td><td>St Margaret's</td><td>Administrator</td></tr></tbody></table>`;

/* Long words that cannot break: a table and a list that cannot fit a narrow window. */
const LONG = ['Margaret Featherstonehaugh', 'margaret.featherstonehaugh-worthington@stmargaretscommunity.example.org',
    'Safeguarding-and-Welfare-Coordinator', '+447700900123456789', '2026-12-26T09:00', 'Administrator'];
const WIDE_LIST = `<div class="portal-data-list mb-3" id="wide"><div class="portal-data-header">${LONG.map((v, i) => `<div class="col">H${i}</div>`).join('')}</div>
<div class="portal-data-row">${LONG.map((v) => `<div class="col">${v}</div>`).join('')}</div></div>`;
const WIDE_TABLE = `<div class="card mb-3"><div class="card-body"><table class="table" id="big"><thead><tr>${LONG.map((v, i) => `<th>Heading ${i}</th>`).join('')}</tr></thead>
<tbody><tr>${LONG.map((v) => `<td><span class="text-nowrap">${v}</span></td>`).join('')}</tr></tbody></table></div></div>`;

/* A heading with no words in it (a tick box column, say). */
const BARE = `<table class="table" id="bare"><thead><tr><th></th><th>Name</th></tr></thead><tbody><tr><td>x</td><td>Margaret</td></tr></tbody></table>`;

const PAGE_BODY = BARE + list('one') + list('two', '', HEADS, 'portal-data-header') + list('off', 'data-portal-cols="off"') + TABLE + WIDE_LIST + WIDE_TABLE;

/* Everything the checks ask of the page, loaded into it. */
const HELP = `
    window.T = {
        list: (id) => document.getElementById(id),
        rows: (id) => [...document.getElementById(id).querySelectorAll('.portal-data-row, .portal-data-header')],
        cells: (row) => [...row.children].filter((e) => e.tagName !== 'INPUT' && !e.classList.contains('portal-col-handle')),
        heads: (id) => window.T.cells(window.T.rows(id)[0]),
        widths: (id) => window.T.heads(id).map((e) => e.getBoundingClientRect().width),
        handle: (id, i) => window.T.heads(id)[i].querySelector('button'),
        all: (id) => [...document.getElementById(id).querySelectorAll('.portal-data-row > *, form > .portal-data-row > *')]
            .filter((e) => e.tagName !== 'INPUT' && e.tagName !== 'FORM')
            .map((e) => { const r = e.getBoundingClientRect(); return [Math.round(r.left * 10) / 10, Math.round(r.width * 10) / 10]; }),
        /* Each full row's cell edges against the heading edges. */
        offBy: (id) => {
            const head = window.T.heads(id).map((e) => e.getBoundingClientRect());
            let worst = 0;
            for (const row of window.T.rows(id).slice(1)) {
                const cells = window.T.cells(row);
                if (row.classList.contains('total')) {
                    const a = cells[0].getBoundingClientRect(), b = cells[1].getBoundingClientRect();
                    worst = Math.max(worst, Math.abs(a.left - head[0].left), Math.abs(a.right - head[2].right),
                        Math.abs(b.left - head[3].left), Math.abs(b.right - head[3].right));
                } else if (cells.length >= head.length) {
                    head.forEach((h, i) => { const r = cells[i].getBoundingClientRect(); worst = Math.max(worst, Math.abs(r.left - h.left), Math.abs(r.width - h.width)); });
                }
            }
            return Math.round(worst * 10) / 10;
        },
        past: (id) => {
            const l = document.getElementById(id), edge = l.getBoundingClientRect().left + l.clientLeft + l.clientWidth;
            return Math.round(Math.max(0, ...[...l.querySelectorAll('.portal-data-row > div, form div')].map((e) => e.getBoundingClientRect().right - edge)));
        },
    };
`;

function escapeAttr(s) {
    return s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
}

const wait = (ms) => new Promise((r) => setTimeout(r, ms));

async function main() {
    if (typeof WebSocket === 'undefined') { console.error('REFUSED: no global WebSocket.'); process.exit(2); }
    const browserPath = BROWSERS.find((p) => existsSync(p) === true);
    if (browserPath === undefined) { console.error('REFUSED: no Chromium-family browser found. Set CHROME_PATH.'); process.exit(2); }
    let sheets;
    try { sheets = cdnSheets(); } catch (error) { console.error(`REFUSED: ${error.message}`); process.exit(2); }

    const links = sheets.slice(0, 2).map(([href, integrity]) =>
        `<link rel="stylesheet" href="${escapeAttr(href)}" integrity="${escapeAttr(integrity)}" crossorigin="anonymous">`).join('');
    const page = (script, body) => `<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">${links}
<link rel="stylesheet" href="/assets/css/portal.css"></head><body>
<main class="portal-main"><div class="container">${body}</div></main>
${script ? '<script defer src="/assets/js/portal-columns.js"></script>' : ''}</body></html>`;

    const work = await mkdtemp(path.join(tmpdir(), 'column-widths-'));
    const types = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2' };
    const server = createServer(async (request, answer) => {
        const url = new URL(request.url, 'http://x').pathname;
        if (url === '/list' || url === '/other' || url === '/plain') {
            answer.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(page(url !== '/plain', PAGE_BODY));
            return;
        }
        const rel = url.startsWith('/assets/') ? decodeURIComponent(url.slice('/assets/'.length)) : null;
        const file = rel === null ? null : path.resolve(ASSETS, rel);
        if (file === null || file.startsWith(path.resolve(ASSETS) + path.sep) === false) {
            answer.writeHead(404).end('not found');
            return;
        }
        try {
            const data = await readFile(file);
            answer.writeHead(200, { 'Content-Type': types[path.extname(file)] ?? 'application/octet-stream' }).end(data);
        } catch { answer.writeHead(404).end('not found'); }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const base = `http://127.0.0.1:${server.address().port}`;

    const edge = spawn(browserPath, ['--headless=new', '--remote-debugging-port=0', `--user-data-dir=${path.join(work, 'profile')}`,
        '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--hide-scrollbars'], { stdio: ['ignore', 'ignore', 'pipe'] });
    let said = '';
    edge.stderr.on('data', (chunk) => { if (said.length < 200000) { said += chunk; } });
    const stop = async () => {
        const ended = new Promise((resolve) => { edge.once('exit', resolve); setTimeout(resolve, 5000); });
        try { edge.kill('SIGTERM'); } catch { /* already gone */ }
        await ended;
        server.close();
        for (let i = 0; i < 20; i += 1) {
            try { await rm(work, { recursive: true, force: true }); return; } catch { await wait(250); }
        }
    };

    let failed = 0;
    let ran = 0;
    const ok = (passed, words) => { ran += 1; if (passed !== true) { failed += 1; } console.log(`  ${passed === true ? '✓' : '✗'} ${words}`); };

    try {
        let wsUrl = null;
        for (let i = 0; i < 200 && wsUrl === null; i += 1) {
            const found = /DevTools listening on (ws:\/\/127\.0\.0\.1:\d+\/\S+)\s/.exec(said);
            if (found !== null) { wsUrl = found[1]; } else { await wait(100); }
        }
        if (wsUrl === null) { throw new Error('the browser never opened its debugging port'); }
        const socket = new WebSocket(wsUrl);
        await new Promise((resolve, reject) => { socket.addEventListener('open', resolve); socket.addEventListener('error', reject); });
        const b = new Browser(socket);
        const errors = [];
        socket.addEventListener('message', (e) => {
            const m = JSON.parse(e.data);
            if (m.method === 'Runtime.exceptionThrown') { errors.push(m.params.exceptionDetails.exception?.description ?? m.params.exceptionDetails.text); }
        });
        const open = async () => {
            b.session = null;
            const target = await b.send('Target.createTarget', { url: 'about:blank' }, false);
            const attached = await b.send('Target.attachToTarget', { targetId: target.targetId, flatten: true }, false);
            b.session = attached.sessionId;
            await b.send('Page.enable');
            await b.send('Runtime.enable');
            await b.send('Page.bringToFront');
            return attached.sessionId;
        };
        const size = (width) => b.send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: false });
        const settle = () => b.evaluate('await new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))); return 1;');
        const loaded = async () => {
            for (let i = 0; i < 300; i += 1) {
                if (await b.evaluate('return document.readyState === "complete";').catch(() => false)) {
                    await b.evaluate(HELP + 'await document.fonts.ready; return 1;');
                    await settle();
                    return;
                }
                await wait(100);
            }
            throw new Error('the page never finished loading');
        };
        const go = async (address) => { await b.send('Page.navigate', { url: base + address }); await wait(150); await loaded(); };
        const ev = async (expr) => b.evaluate(`return ${expr};`);
        const centre = (expr) => ev(`(() => { ${expr}.scrollIntoView({ block: 'center', behavior: 'instant' }); const r = ${expr}.getBoundingClientRect(); return [r.left + r.width / 2, r.top + r.height / 2]; })()`);
        const mouse = (type, x, y, extra = {}) => b.send('Input.dispatchMouseEvent', { type, x, y, button: 'left', buttons: type === 'mouseReleased' ? 0 : 1, clickCount: 1, ...extra });
        const drag = async (expr, dx) => {
            const [x, y] = await centre(expr);
            await mouse('mousePressed', x, y);
            await mouse('mouseMoved', x + dx / 2, y);
            await mouse('mouseMoved', x + dx, y);
            await mouse('mouseReleased', x + dx, y);
            await settle();
        };
        const click = async (expr) => { const [x, y] = await centre(expr); await mouse('mousePressed', x, y); await mouse('mouseReleased', x, y); await settle(); };
        const key = async (name, code, modifiers = 0, text = undefined) => {
            await b.send('Input.dispatchKeyEvent', { type: text === undefined ? 'rawKeyDown' : 'keyDown', key: name, code: name, windowsVirtualKeyCode: code, modifiers, text });
            await b.send('Input.dispatchKeyEvent', { type: 'keyUp', key: name, code: name, windowsVirtualKeyCode: code, modifiers });
            await settle();
        };
        const sum = (a) => a.reduce((x, y) => x + y, 0);
        const near = (a, b2, by = 1.5) => Math.abs(a - b2) <= by;

        await open();

        console.log('An untouched page is as it was without the script');
        for (const width of [768, 1024, 1440]) {
            await size(width);
            await go('/plain');
            const before = await ev(`['one', 'two', 'off'].map((i) => T.all(i))`);
            await go('/list');
            const after = await ev(`['one', 'two', 'off'].map((i) => T.all(i).filter((c) => c !== null))`);
            ok(JSON.stringify(before) === JSON.stringify(after), `${width}px: every cell of every list measures the same`);
        }

        await size(1440);
        await go('/list');
        console.log('The controls');
        ok(await ev(`T.list('one').querySelectorAll('.portal-col-handle').length`) === 5, 'one control on each heading but the last');
        ok(await ev(`T.list('off').querySelectorAll('button.portal-col-handle').length`) === 0, 'a list marked "off" gets none');
        ok(await ev(`document.querySelectorAll('#tbl th button').length`) === 2, 'a real table gets them too');
        ok(await ev(`[...document.querySelectorAll('.portal-col-handle')].every((h) => h.getAttribute('aria-label') && h.getBoundingClientRect().width >= 24 && h.getBoundingClientRect().height >= 24)`), 'every control has a name and is at least 24px each way');
        ok(await ev(`T.handle('one', 0).getAttribute('aria-label')`) === 'Adjust width of Date column', 'the name says which column');

        ok(await ev(`document.querySelector('#bare th button').getAttribute('aria-label')`) === 'Adjust width of column 1', 'a heading with no words is named by its place');

        console.log('Dragging');
        const w0 = await ev(`T.widths('one')`);
        const two0 = await ev(`T.all('two')`);
        await drag(`T.handle('one', 1)`, 60);
        const w1 = await ev(`T.widths('one')`);
        ok(near(w1[1], w0[1] + 60, 3) && near(w1[2], w0[2] - 60, 3), `60px moves from the next column (${Math.round(w1[1] - w0[1])} / ${Math.round(w1[2] - w0[2])})`);
        ok(near(sum(w1), sum(w0), 2), 'the headings together stay as wide as before');
        ok(await ev(`T.offBy('one')`) <= 1, `every row, the form's row and the Total row stay under their headings (${await ev(`T.offBy('one')`)}px)`);
        ok(await ev(`T.past('one')`) === 0, 'nothing passes the right edge');
        ok(JSON.stringify(await ev(`T.all('two')`)) === JSON.stringify(two0), 'the other list is untouched');
        ok(await ev(`document.querySelector('.portal-col-panel') === null`), 'a drag does not open the panel');
        ok(await ev(`document.querySelector('[aria-live]').textContent.startsWith('Service type column:')`), 'the change is announced');

        await drag(`T.handle('one', 0)`, -1000);
        ok(await ev(`(() => { const c = T.cells(T.rows('one')[2])[0]; const s = c.querySelector('strong'); return c.getBoundingClientRect().width >= 48 && s.getBoundingClientRect().right <= c.getBoundingClientRect().right + 0.5 && c.scrollWidth <= c.clientWidth + 1; })()`), 'a column cannot be squeezed below its longest word');
        ok(await ev(`T.offBy('one')`) <= 1 && await ev(`T.past('one')`) === 0, 'and the rows still line up, inside the list');
        await drag(`T.handle('one', 0)`, 1000);
        ok(await ev(`T.past('one')`) === 0, 'dragging far the other way stops at the neighbour\'s smallest width');

        console.log('Keyboard and the panel');
        await ev(`(T.handle('one', 2).focus(), 1)`);
        const k0 = await ev(`T.widths('one')`);
        await key('ArrowRight', 39);
        const k1 = await ev(`T.widths('one')`);
        ok(near(k1[2], k0[2] + 16), `Right widens by 16px (${Math.round(k1[2] - k0[2])})`);
        await key('ArrowLeft', 37, 8);
        const k2 = await ev(`T.widths('one')`);
        ok(k2[2] < k1[2] - 20, `Shift+Left narrows by a bigger step (${Math.round(k2[2] - k1[2])})`);
        await key('Enter', 13, 0, '\r');
        ok(await ev(`document.querySelector('.portal-col-panel[role="dialog"]') !== null && document.activeElement.textContent === 'Narrower'`), 'Enter opens the panel with the focus in it');
        await ev(`(document.querySelector('[data-portal-col-do="wide"]').click(), 1)`);
        await settle();
        ok((await ev(`T.widths('one')`))[2] > k2[2] + 20, 'Wider widens');
        await ev(`(document.querySelector('[data-portal-col-do="narrow"]').focus(), 1)`);
        await key('Escape', 27);
        ok(await ev(`document.querySelector('.portal-col-panel') === null && document.activeElement === T.handle('one', 2)`), 'Escape closes it and returns the focus');
        await click(`T.handle('one', 2)`);
        ok(await ev(`document.querySelector('.portal-col-panel') !== null`), 'a click opens it too');
        await click(`document.querySelector('[data-portal-col-do="reset"]')`);
        ok(await ev(`!T.list('one').classList.contains('portal-cols-set') && T.list('one').querySelectorAll('.portal-col').length === 0 && sessionStorage.length === 0`), 'Reset all widths puts everything back and forgets');
        const back = await ev(`T.widths('one')`);
        ok(back.every((w, i) => near(w, w0[i])), 'the widths are the original ones');

        console.log('Touch');
        const [tx, ty] = await centre(`T.handle('one', 1)`);
        await b.send('Emulation.setTouchEmulationEnabled', { enabled: true });
        await b.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: tx, y: ty }] });
        await b.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: tx + 25, y: ty }] });
        await b.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: tx + 50, y: ty }] });
        await b.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await settle();
        ok(near((await ev(`T.widths('one')`))[1], w0[1] + 50, 3), 'a finger drags the divider');
        await b.send('Emulation.setTouchEmulationEnabled', { enabled: false });

        console.log('What is remembered');
        await drag(`T.handle('one', 1)`, 10);
        const kept = await ev(`T.widths('one')`);
        await go('/list?page=2');
        ok((await ev(`T.widths('one')`)).every((w, i) => near(w, kept[i])), 'kept across a reload and a changed query string');
        ok(await ev(`!T.list('two').classList.contains('portal-cols-set')`), 'the second list with the same headings keeps its own');
        await go('/other');
        ok((await ev(`T.widths('one')`)).every((w, i) => near(w, w0[i])), 'another page is not affected');
        await go('/list');

        console.log('Rows and lists added later');
        await ev(`(T.list('one').insertAdjacentHTML('beforeend', ${JSON.stringify(row())}), 1)`);
        await settle();
        ok(await ev(`T.offBy('one')`) <= 1, 'a row added by a script takes the widths');
        await ev(`(() => { const old = T.list('one'); const html = old.outerHTML; const box = document.createElement('div'); box.innerHTML = html; const fresh = box.firstElementChild; fresh.className = 'portal-data-list mb-3'; fresh.querySelectorAll('.portal-col-handle').forEach((h) => h.remove()); fresh.querySelectorAll('.portal-col').forEach((c) => { c.classList.remove('portal-col'); c.removeAttribute('style'); }); fresh.removeAttribute('style'); old.replaceWith(fresh); return 1; })()`);
        await settle();
        ok((await ev(`T.widths('one')`)).every((w, i) => near(w, kept[i])) && await ev(`T.list('one').querySelectorAll('.portal-col-handle').length`) === 5, 'a list drawn again takes the saved widths');

        console.log('The other spelling of a heading row');
        const b0 = await ev(`T.widths('two')`);
        await drag(`T.handle('two', 1)`, 60);
        ok((await ev(`T.widths('two')`))[1] > b0[1] + 30 && await ev(`T.offBy('two')`) <= 1, 'a bare portal-data-header works the same');

        console.log('A real table');
        const t0 = await ev(`[...document.querySelectorAll('#tbl th')].map((e) => e.getBoundingClientRect().width)`);
        await drag(`document.querySelector('#tbl th button')`, 80);
        const t1 = await ev(`[...document.querySelectorAll('#tbl th')].map((e) => e.getBoundingClientRect().width)`);
        ok(near(t1[0], t0[0] + 80, 4) && near(sum(t1), sum(t0), 2), `the column widens and the table does not (${Math.round(t1[0] - t0[0])}px)`);

        console.log('Nothing is ever squeezed or out of reach');
        /* Any cell whose words spill out of it, and whether the last column can be scrolled to. */
        /* The words themselves are measured: the divider control sticks out of its heading cell on purpose. */
        const spill = (sel) => ev(`[...document.querySelectorAll('${sel}')].filter((c) => { const g = document.createRange(); g.selectNode([...c.childNodes].find((n) => n.nodeType === 3 || n.nodeName !== 'BUTTON')); return g.getBoundingClientRect().right > c.getBoundingClientRect().right + 1; }).length`);
        const reach = (box, last) => ev(`(() => { const x = document.querySelector('${box}'); x.scrollLeft = 1e6; const r = [...document.querySelectorAll('${last}')].pop().getBoundingClientRect(); const e = x.getBoundingClientRect(); const o = getComputedStyle(x).overflowX; const need = x.scrollWidth > x.clientWidth + 1; const out = [r.right <= e.right + 1 && (!need || o === 'auto' || o === 'scroll'), x.scrollLeft > 0]; x.scrollLeft = 0; return out; })()`);
        const wideCells = '#wide .col';
        const bigCells = '#big th, #big td';
        await drag(`T.handle('wide', 1)`, 40);
        await drag(`document.querySelector('#big th button')`, 40);
        for (const width of [1440, 768]) {
            await size(width);
            await settle();
            await settle();
            ok(await spill(wideCells) === 0, `${width}px: no words spill out of a cell of an adjusted long list`);
            ok((await reach('#wide', '#wide .portal-data-row .col'))[0], `${width}px: its last column can be scrolled to`);
            ok(await spill(bigCells) === 0, `${width}px: no words spill out of an adjusted long table`);
            ok((await ev(`(() => { const x = document.querySelector('#big').parentElement; return x.scrollWidth <= x.clientWidth || getComputedStyle(x).overflowX === 'auto'; })()`)), `${width}px: the table's box scrolls sideways when it must`);
        }
        const headRow = await ev(`[...document.querySelectorAll('#wide .portal-data-header, #wide .portal-data-row')].map((row) => Math.round(Math.max(...[...row.children].map((c) => c.getBoundingClientRect().right)) - row.getBoundingClientRect().right))`);
        ok(headRow.every((x) => x <= 0), `the heading row and the rows reach round all their cells when they overflow (${headRow.join(', ')})`);
        await size(1440);
        await go('/list');
        const big = () => ev(`[...document.querySelectorAll('#big th')].map((e) => Math.round(e.getBoundingClientRect().width))`);
        const bigKept = await big();
        await ev(`(sessionStorage.clear(), 1)`);
        await go('/list');
        const bigPlain = await big();
        await drag(`document.querySelector('#big th button')`, 120);
        const bigSet = await big();
        await go('/list');
        ok((await big()).every((w, i) => near(w, bigSet[i], 2)) && !bigSet.every((w, i) => near(w, bigPlain[i], 2)), `a reloaded table takes its saved widths (${bigKept.length} columns)`);
        await size(768);
        await go('/list');
        ok(await spill(bigCells) === 0, 'a table reloaded on a narrower window spills nothing');

        /* Pressing on at a column's smallest width must not keep widening. */
        const tableWidth = () => ev(`document.querySelector('#big').getBoundingClientRect().width`);
        for (const [name, code] of [['ArrowLeft', 37], ['ArrowRight', 39]]) {
            await ev(`(document.querySelector('#big th button').focus(), 1)`);
            for (let i = 0; i < 20; i += 1) { await key(name, code, 8); }
            const first = await tableWidth();
            for (let i = 0; i < 20; i += 1) { await key(name, code, 8); }
            const second = await tableWidth();
            ok(second - first <= 2, `further ${name} presses at the limit leave the table as wide as it was (${Math.round(first)} then ${Math.round(second)})`);
        }
        await size(1440);

        console.log('A new tab starts afresh');
        await go('/list');
        await drag(`T.handle('one', 1)`, 40);
        const mine = await ev(`T.widths('one')`);
        await open();
        await size(1440);
        await go('/list');
        ok((await ev(`T.widths('one')`)).every((w, i) => near(w, w0[i])) && !near(mine[1], w0[1], 10), 'widths are not carried into another tab');

        console.log('The panel');
        await ev(`(T.handle('one', 2).focus(), 1)`);
        await key('Enter', 13, 0, '\r');
        await ev(`(window.scrollBy(0, 40), document.querySelector('[data-portal-col-do="wide"]').focus(), 1)`);
        await key('Enter', 13, 0, '\r');
        await wait(200);
        ok(await ev(`document.querySelector('.portal-col-panel') !== null && document.activeElement.textContent === 'Wider'`), 'a change that scrolls the page leaves the panel open with its focus');
        await ev(`(document.querySelector('[data-portal-col-do="reset"]').focus(), 1)`);
        await key('Tab', 9);
        ok(await ev(`document.querySelector('.portal-col-panel') === null && document.activeElement === T.handle('one', 2)`), 'tabbing out of the panel closes it and returns to the button');
        const [ex, ey] = await centre(`T.handle('one', 2)`);
        await ev(`(T.handle('one', 2).focus(), 1)`);
        await mouse('mousePressed', ex, ey);
        await mouse('mouseMoved', ex + 30, ey);
        await key('Escape', 27);
        await mouse('mouseReleased', ex + 30, ey);
        await settle();
        await ev(`(T.handle('one', 2).focus(), 1)`);
        await key('Enter', 13, 0, '\r');
        ok(await ev(`document.querySelector('.portal-col-panel') !== null`), 'after a drag given up with Escape, Enter opens the panel at once');
        await key('Escape', 27);
        ok(await ev(`[...document.querySelectorAll('.portal-col-handle')].every((h) => !/column \\d+ column/.test(h.getAttribute('aria-label')))`), 'no control says "column" twice');

        console.log('Phone and print');
        await go('/list');
        await size(390);
        await settle();
        const narrow = await ev(`T.all('one')`);
        await go('/plain');
        const plain = await ev(`T.all('one')`);
        ok(JSON.stringify(narrow) === JSON.stringify(plain), `at 390px saved widths change nothing`);
        await go('/list');
        ok(await ev(`[...document.querySelectorAll('.portal-col-handle')].every((h) => h.getClientRects().length === 0)`), 'at 390px there are no controls');
        await size(1440);
        await settle();
        ok(await ev(`T.offBy('one')`) <= 1 && await ev(`T.past('one')`) === 0, 'back on a wide screen the saved widths apply again');
        await b.send('Emulation.setEmulatedMedia', { media: 'print' });
        await settle();
        const printed = await ev(`[getComputedStyle(T.heads('one')[0]).flexGrow, getComputedStyle(T.handle('one', 0)).display]`);
        ok(printed[0] === '0' && printed[1] === 'none', 'printing ignores the widths and hides the controls');
        await b.send('Emulation.setEmulatedMedia', { media: '' });

        console.log('Storage refused');
        await open();
        await size(1440);
        await b.send('Page.addScriptToEvaluateOnNewDocument', { source: `Object.defineProperty(window, 'sessionStorage', { get() { throw new Error('blocked'); } });` });
        await go('/list');
        const s0 = await ev(`T.widths('one')`);
        await drag(`T.handle('one', 1)`, 40);
        ok((await ev(`T.widths('one')`))[1] > s0[1] + 30, 'with storage blocked the columns still change');
        ok(errors.length === 0, `no script errors (${errors.join(' | ')})`);
    } finally {
        await stop();
    }

    console.log('');
    console.log(failed === 0 ? `OK: all ${ran} checks passed.` : `FAIL: ${failed} of ${ran} checks failed.`);
    process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error(`REFUSED: ${error.message}`);
    process.exit(2);
});
