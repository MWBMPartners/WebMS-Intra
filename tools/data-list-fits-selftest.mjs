/**
 * -----------------------------------------------------------------------------
 * File:        tools/data-list-fits-selftest.mjs
 * Description: Draws the portal's list component (`portal-data-list`) and the
 *              few other shapes that were cut off with real-looking words, in
 *              a real browser at 390, 768, 1024 and 1440px with the portal's
 *              real stylesheet, and fails if anything is cut off or runs off
 *              the screen.
 * Package:     Portal\Tools
 * Author:      MWBM Partners Ltd (t/a MWservices)
 * Copyright:   2026-present MWBM Partners Ltd (t/a MWservices) - All Rights Reserved
 * Version:     1.0.0
 * -----------------------------------------------------------------------------
 *
 * WHY THIS EXISTS
 *   Pages size a list's cells with Bootstrap's `col-md-N`, which add up to 100%
 *   and may not shrink, and the row puts a 16px gap between them. So the last
 *   column — usually the buttons — was cut off by the list at EVERY desktop
 *   width: "ACT" for "Actions" on Admin, Migrations and on Settings, on a live
 *   installation. The page itself was not too wide, so no check of the page's
 *   width could see it. This asks the question that was never asked: is the
 *   right-hand edge of every cell inside its list?
 *
 *   It also opens and closes an accordion section at 390px with Bootstrap's
 *   real script: a stylesheet rule keyed on a <noscript> sibling once held
 *   every section on Settings open, with scripts on.
 *
 * WHAT IT CANNOT SHOW, said plainly
 *   * A real page. The fixtures are the shapes the faults were found in; a page
 *     can still be too wide for a reason of its own.
 *   * How it LOOKS. That needs an eye; nothing here judges it.
 *
 * WHAT IT NEEDS
 *   node with a global WebSocket, php (to read the stylesheet addresses out of
 *   Asset.php), a Chromium-family browser (CHROME_PATH, Edge, Chrome or
 *   Chromium), and the internet (Bootstrap comes from the address the portal
 *   loads it from). It REFUSES (exit 2) without any of them.
 *
 * FOR PLANTING A FAULT
 *   DATA_LIST_SELFTEST_ASSETS may name another copy of web/public_html/assets.
 *
 * Usage:  node tools/data-list-fits-selftest.mjs
 *         exit 0 everything fits; 1 something does not; 2 refused.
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
const ASSETS = process.env.DATA_LIST_SELFTEST_ASSETS
    ?? path.join(ROOT, 'web', 'public_html', 'assets');
const ASSET_PHP = path.join(ROOT, 'web', '_core', 'Asset.php');

/* 📐 A phone, a tablet at the width the rows become columns, the owner's
      desktop window, and a wide desktop. */
const WIDTHS = [390, 768, 1024, 1440];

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

const NAME = 'Margaret Featherstonehaugh-Worthington';
const EMAIL = 'margaret.featherstonehaugh-worthington@stmargaretscommunity.example.org';

/* One list: a header row and one data row, in the markup the pages write. */
function list(id, cols, cells) {
    const head = cols.map((n, i) => `<div class="col-md-${n}${i === cols.length - 1 ? ' text-end' : ''}">${i === cols.length - 1 ? 'Actions' : 'Column'}</div>`).join('');
    const body = cells.map(([cls, html], i) => `<div class="col-12 col-md-${cols[i]} ${cls}">${html}</div>`).join('');
    return `<div class="portal-data-list mb-3" id="${id}">
      <div class="portal-data-row portal-data-header d-none d-md-flex">${head}</div>
      <div class="portal-data-row">${body}</div></div>`;
}

const FIXTURE = [
    // Admin, Migrations.
    list('migrations', [4, 2, 3, 3], [
        ['', '<code class="small">326_invite_resend_and_sign_in_notice.sql</code>'],
        ['', '<span class="badge bg-success">Applied</span>'],
        ['', '<small>2026-12-16 22:47:29</small>'],
        ['text-md-end', '<span class="text-muted small">Already applied</span>']]),
    // Settings: a long key and a value with nowhere to break.
    list('settings', [4, 4, 2, 2], [
        ['', '<code class="small">safeguarding.dbs_required_for_coordinators</code>'],
        ['text-break', '<span class="small">fcm.googleapis.com,updates.push.services.mozilla.com,web.push.apple.com</span>'],
        ['small', '2026-12-16 22:47:29'],
        ['text-md-end', '<button class="btn btn-sm btn-outline-primary">E</button> <button class="btn btn-sm btn-outline-danger">D</button>']]),
    // Admin, Users: five columns, so four gaps, and a long e-mail address.
    list('users', [3, 3, 2, 2, 2], [
        ['', `<strong>${NAME}</strong>`],
        ['text-break', `<small>${EMAIL}</small>`],
        ['', '<span class="text-muted small">No roles</span>'],
        ['', '<span class="badge bg-success">Active</span>'],
        ['text-md-end', '<button class="btn btn-sm btn-outline-primary">Edit</button> <button class="btn btn-sm btn-outline-secondary">Roles</button>']]),
    // An e-mail LINK needs no class on its cell.
    list('mailto', [6, 4, 2], [
        ['', `<a href="mailto:${EMAIL}">${EMAIL}</a>`],
        ['', 'Treasurer'],
        ['text-md-end', '<button class="btn btn-sm btn-outline-primary">Edit</button>']]),
].join('\n')
/* Cells sized with a bare col-N at every width, as /assets/orgs draws them. */
+ `<div class="portal-data-list mb-3" id="bare"><div class="portal-data-row">
     <div class="col-3"><strong>${NAME}</strong></div>
     <div class="col-3 small text-break">${EMAIL}</div>
     <div class="col-6">Harvest supper</div></div></div>
   <div class="card mb-3"><div class="card-body" id="badge-box" style="width: 200px">
     <span class="badge bg-info">${NAME} harvest supper planning</span></div></div>
   <div class="mb-3" id="select-box" style="width: 250px">
     <select class="form-select form-select-sm w-auto"><option>— Unassigned — ${NAME} and Bartholomew Cholmondeley-Smythe (3 open)</option></select></div>
   <div class="card mb-3"><div class="card-body" id="table-box" style="width: 200px">
     <table class="table"><tr><td style="min-width: 400px">A table wider than its card</td></tr></table></div></div>
   <div class="mb-3" id="buttons-box"><div class="d-flex gap-2">
     ${['Download', 'Statistics', 'Reconcile', 'Duplicate', 'Archive', 'Categories', 'Statements']
         .map((w) => `<a class="btn btn-outline-primary">${w}</a>`).join('')}</div></div>
   <div class="mb-3" id="group-box"><div class="btn-group btn-group-sm">
     ${['New', 'Assigned', 'Contacted', 'Complete', 'Archived', 'Everything']
         .map((w) => `<a class="btn btn-outline-secondary">${w}</a>`).join('')}</div></div>
   <noscript><p>Scripts are off.</p></noscript>
   <div class="accordion mb-3" id="acc">
     ${['one', 'two'].map((n) => `<div class="accordion-item">
       <h2 class="accordion-header"><button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#acc-${n}">Group ${n}</button></h2>
       <div id="acc-${n}" class="accordion-collapse collapse" data-bs-parent="#acc"><div class="accordion-body">${list('acc-list-' + n, [4, 4, 2, 2], [['', 'Key'], ['', 'Value'], ['', 'Today'], ['', 'Edit']])}</div></div>
     </div>`).join('')}</div>
   <div id="stubborn"><div class="portal-data-list"><div class="portal-data-row">
     <div class="col-12 col-md-6">${'unbreakable'.repeat(14)}</div>
     <div class="col-12 col-md-6">${'unbreakable'.repeat(14)}</div></div></div></div>`;

/* Every question is answered in the page, as [passed, words]. `mobile: false`
   below matters: with `mobile: true` Chromium WIDENS the viewport to fit wide
   content, and a width test passes on a broken page. */
const MEASURE = `
    await document.fonts.ready;
    const out = [];
    const wide = window.innerWidth >= 768;
    const $ = (s) => document.querySelector(s);
    document.querySelectorAll('.accordion-collapse.show').forEach((e) => e.classList.remove('show'));
    for (const id of ['migrations', 'settings', 'users', 'mailto', 'bare']) {
        const list = document.getElementById(id);
        const edge = list.getBoundingClientRect().left + list.clientLeft + list.clientWidth;
        let worst = 0;
        for (const el of list.querySelectorAll('*')) {
            const r = el.getBoundingClientRect();
            if (r.width === 0 && r.height === 0) { continue; }
            worst = Math.max(worst, r.right - edge);
        }
        out.push([worst <= 0.5, id + ' list: nothing is past its right-hand edge (furthest ' + Math.round(worst) + 'px)']);
        out.push([list.scrollWidth <= list.clientWidth + 1, id + ' list: it does not need scrolling sideways (' + list.scrollWidth + ' in ' + list.clientWidth + ')']);
        if (wide && id !== 'bare') {
            const rows = list.querySelectorAll('.portal-data-row');
            const lefts = (row) => [...row.children].map((c) => c.getBoundingClientRect().left);
            const a = lefts(rows[0]), b = lefts(rows[1]);
            const off = Math.max(...a.map((x, i) => Math.abs(x - b[i])));
            out.push([off <= 24, id + ' list: the headings stay over their columns (worst ' + Math.round(off) + 'px)']);
        }
    }
    const inside = (boxSel, childSel, words) => {
        const box = $(boxSel), edge = box.getBoundingClientRect().right;
        let worst = 0;
        for (const el of box.querySelectorAll(childSel)) { worst = Math.max(worst, el.getBoundingClientRect().right - edge); }
        out.push([worst <= 0.5, words + ' (furthest ' + Math.round(worst) + 'px past)']);
    };
    inside('#badge-box', '.badge', 'a long badge in a card wraps inside the card');
    inside('#select-box', 'select', 'a w-auto drop-down with a long option stays inside its space');
    const tb = $('#table-box');
    out.push([tb.scrollWidth > tb.clientWidth && getComputedStyle(tb).overflowX === 'auto', 'a table wider than its card can be scrolled to']);
    if (window.innerWidth < 992) { inside('#buttons-box', '.btn', 'a row of seven buttons wraps'); }
    if (window.innerWidth < 576) { inside('#group-box', '.btn', 'six joined-up filter buttons wrap on a phone'); }
    if (window.innerWidth < 576) {
        const panel = (n) => $('#acc-' + n);
        const head = (n) => $('[data-bs-target="#acc-' + n + '"]');
        const shown = (n) => getComputedStyle(panel(n)).display !== 'none' && panel(n).getBoundingClientRect().height > 0;
        const press = async (n) => { head(n).click(); await new Promise((r) => setTimeout(r, 900)); };
        out.push([!shown('one') && !shown('two'), 'accordion sections after a <noscript> start closed']);
        await press('one');
        out.push([shown('one'), 'tapping a section heading opens it']);
        await press('two');
        out.push([shown('two') && !shown('one'), 'tapping another heading opens that one and closes the first']);
        await press('two');
        out.push([!shown('two'), 'tapping the open heading closes it']);
    }
    if (wide) {
        const s = $('#stubborn .portal-data-list');
        out.push([s.scrollWidth > s.clientWidth && getComputedStyle(s).overflowX === 'auto', 'a row that cannot fit at all can be scrolled to, not cut off']);
    }
    return out;
`;

/* The premise: the real stylesheets applied. */
const PREMISE = `
    const card = document.querySelector('.card');
    return {
        bootstrap: card !== null && getComputedStyle(card).display === 'flex',
        script: typeof window.bootstrap === 'object',
        portal: getComputedStyle(document.documentElement).getPropertyValue('--portal-text') !== '',
    };
`;

function escapeAttr(s) {
    return s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
}

async function main() {
    if (typeof WebSocket === 'undefined') {
        console.error(`REFUSED: this node (${process.version}) has no global WebSocket.`);
        process.exit(2);
    }
    const browserPath = BROWSERS.find((p) => existsSync(p) === true);
    if (browserPath === undefined) {
        console.error('REFUSED: no Chromium-family browser found. Set CHROME_PATH.');
        process.exit(2);
    }

    let sheets;
    try {
        sheets = cdnSheets();
    } catch (error) {
        console.error(`REFUSED: could not read the stylesheet addresses: ${error.message}`);
        process.exit(2);
    }
    console.log(`Browser: ${browserPath}`);
    console.log(`Serving assets from: ${ASSETS}`);

    const cdnLinks = sheets.map(([href, integrity]) =>
        `<link rel="stylesheet" href="${escapeAttr(href)}" integrity="${escapeAttr(integrity)}" crossorigin="anonymous">`);
    const page = `<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/assets/css/brand-fonts.css">
${cdnLinks[0]}
${cdnLinks[1]}
<link rel="stylesheet" href="/assets/css/portal.css">
</head><body>
<main class="portal-main" id="main-content"><div class="container">
${FIXTURE}
</div></main>
<script src="${escapeAttr(sheets[2][0])}" integrity="${escapeAttr(sheets[2][1])}" crossorigin="anonymous"></script>
</body></html>`;

    const work = await mkdtemp(path.join(tmpdir(), 'data-list-fits-'));
    const profile = path.join(work, 'profile');

    /* Node serves the page and the real asset files; nothing else is needed.
       Only paths under /assets/ are served, resolved inside ASSETS and refused
       if they climb out of it. Port 0 lets the system pick a free port. */
    const types = { '.css': 'text/css', '.woff2': 'font/woff2', '.html': 'text/html; charset=utf-8' };
    const server = createServer(async (request, answer) => {
        const url = new URL(request.url, 'http://x').pathname;
        if (url === '/' || url === '/index.html') {
            answer.writeHead(200, { 'Content-Type': types['.html'] }).end(page);
            return;
        }
        const rel = url.startsWith('/assets/') ? decodeURIComponent(url.slice('/assets/'.length)) : null;
        const file = rel === null ? null : path.resolve(ASSETS, rel);
        if (file === null || file.startsWith(path.resolve(ASSETS) + path.sep) === false) {
            answer.writeHead(404).end('not found');
            return;
        }
        try {
            const body = await readFile(file);
            answer.writeHead(200, { 'Content-Type': types[path.extname(file)] ?? 'application/octet-stream' });
            answer.end(body);
        } catch {
            answer.writeHead(404).end('not found');
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const port = server.address().port;

    const edge = spawn(browserPath, [
        '--headless=new',
        '--remote-debugging-port=0',
        `--user-data-dir=${profile}`,
        '--no-first-run',
        '--no-default-browser-check',
        '--disable-gpu',
        '--hide-scrollbars',
    ], { stdio: ['ignore', 'ignore', 'pipe'] });
    // The browser prints its own debugging address when it is ready. Reading it
    // from there means nothing read out of a file decides where this connects.
    // The listener also keeps the pipe drained, so the browser cannot block on it.
    let said = '';
    edge.stderr.on('data', (chunk) => { if (said.length < 200000) { said += chunk; } });

    /* Wait for the browser to EXIT before removing its profile: deleting at
       once raced its cache writer (csrf-carriers-selftest.mjs learned that). */
    const stop = async () => {
        const ended = new Promise((resolve) => { edge.once('exit', resolve); setTimeout(resolve, 5000); });
        try { edge.kill('SIGTERM'); } catch { /* already gone */ }
        await ended;
        try { server.close(); } catch { /* already closed */ }
        for (let i = 0; i < 20; i += 1) {
            try { await rm(work, { recursive: true, force: true }); return; } catch {
                await new Promise((r) => setTimeout(r, 250));
            }
        }
        console.log(`NOTE: could not remove ${work} — please delete it by hand.`);
    };

    let failed = 0;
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

        for (const width of WIDTHS) {
            await browser.send('Emulation.setDeviceMetricsOverride',
                { width, height: 800, deviceScaleFactor: 1, mobile: false });
            await browser.send('Page.navigate', { url: `http://127.0.0.1:${port}/` });
            let ready = false;
            for (let i = 0; i < 300 && ready === false; i += 1) {
                ready = await browser.evaluate('return document.readyState === "complete";').catch(() => false);
                if (ready === false) { await new Promise((r) => setTimeout(r, 100)); }
            }
            if (ready === false) { throw new Error('the page never finished loading'); }

            const premise = await browser.evaluate(PREMISE);
            if (premise.bootstrap !== true || premise.script !== true || premise.portal !== true) {
                throw new Error(`a stylesheet did not apply at ${width}px (${JSON.stringify(premise)}); `
                    + 'is the internet reachable? Measuring without them would measure nothing.');
            }
            const viewport = await browser.evaluate('return window.innerWidth;');
            if (viewport !== width) {
                throw new Error(`asked for ${width}px and the page reports ${viewport}px, so nothing measured would mean anything`);
            }

            const results = await browser.evaluate(MEASURE);
            if (results.length === 0) { throw new Error('nothing was measured'); }
            for (const [passed, words] of results) {
                if (passed !== true) { failed += 1; }
                console.log(`  ${passed === true ? '✓' : '✗'} ${width}px: ${words}`);
            }
        }
    } finally {
        await stop();
    }

    console.log('');
    console.log(failed === 0
        ? `OK: nothing is cut off at ${WIDTHS.join(', ')}px.`
        : `FAIL: ${failed} problem(s) above.`);
    process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error(`REFUSED: ${error.message}`);
    process.exit(2);
});
