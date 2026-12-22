/**
 * The noticeboard in a real browser: what the board does with the portal's answers (#1162).
 *
 * Path: tools/noticeboard-board-browser-selftest.mjs
 *
 * WHY THIS EXISTS
 * ---------------
 * The board's screen code is a GENERATED bundle that carries a few hand-edits
 * (marked "WebMS hand-edit (#1162)", listed in DEV_NOTES.md), and the host that
 * talks to the portal is a script inside index.php. None of what matters here
 * can be seen by reading either file or by driving the PHP handler: it is what
 * the two do together in a browser. This test loads the REAL bundle, the REAL
 * React, the REAL host script lifted out of index.php (PHP echoes replaced by
 * fixed values) and the REAL portal.js, against a stand-in API whose faults it
 * switches on and off, in headless Edge or Chrome.
 *
 * It is also what stops a regenerated bundle from quietly dropping the
 * hand-edits: sections A, C, D, E, F and G each fail without theirs, section L
 * fails without edit 15 (the upload that outlives its form), and section I
 * plants the loss of edit 3 and shows the host says so.
 *
 * WHAT IT CANNOT SHOW: the stand-in API is not the real handler (that is
 * tools/noticeboard-save-selftest.php, against a real database), it has no CSP,
 * and it is Chromium only. Safari, Firefox and real phones are not covered.
 *
 * REFUSES rather than skips when node has no WebSocket or no browser is found.
 */
import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { readFile, mkdtemp, mkdir, rm } from 'node:fs/promises';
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
const PUBLIC = path.join(ROOT, 'web', 'public_html');
const PAGE_SOURCE = path.join(ROOT, 'web', '_apps', 'noticeboard', 'index.php');
const BUNDLE_PATH = '/assets/noticeboard/noticeboard.noeval.js';
const BUNDLE_FILE = path.join(PUBLIC, BUNDLE_PATH);

let passed = 0;
let failed = 0;
function check(name, got, want) {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok === true) { passed += 1; console.log(`  ✓ ${name}`); return; }
    failed += 1;
    console.log(`  ✗ ${name}`);
    console.log(`      wanted: ${JSON.stringify(want)}`);
    console.log(`      got:    ${JSON.stringify(got)}`);
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/** The inline host script of index.php, PHP echoes replaced by fixed values. */
async function hostFromRealPage() {
    const raw = (await readFile(PAGE_SOURCE, 'utf8')).replace(/ nonce="<\?php[\s\S]*?\?>"/g, '');
    const tags = [...raw.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script[^>]*>/gi)];
    const hit = tags.find((m) => /window\.NoticeboardHost\s*=/.test(m[1]) === true);
    if (hit === undefined) { return null; }
    return hit[1]
        .replace(/<\?php echo json_encode\(\$csrf\); \?>/g, '"tok0"')
        .replace(/<\?php echo json_encode\(\(string\)[\s\S]*?\?>/g, '"Test Church"')
        .replace(/<\?php echo json_encode\(Site::url\('privacy'\)[\s\S]*?\?>/g, '"/privacy"')
        .replace(/<\?php\s+\$supportEmail[\s\S]*?\?>/g, '"mailto:office@example.test"')
        .replace(/<\?php echo \$isAdmin === true \? 'true' : 'false'; \?>/g, 'true')
        .replace(/<\?php echo Router::urlForScript\('([^']+)'\); \?>/g, '/$1')
        // 🏷️ #1257: the board's own words (none), its colours (none: today's look), and its number (0 = before boards).
        .replace(/<\?php echo json_encode\(\$boardWords[\s\S]*?\?>/g, '{}')
        .replace(/<\?php echo json_encode\(\$boardCategories[\s\S]*?\?>/g, '[]')
        .replace(/<\?php echo json_encode\(\['colours'[\s\S]*?\?>/g, '{}')
        .replace(/<\?php echo \$boardId; \?>/g, '0')
        // 🏷️ #1257 (B2): the line under the heading (none), what an upload accepts, and whether the PDF can be made here.
        .replace(/<\?php echo json_encode\(\$boardSubtitle[\s\S]*?\?>/g, JSON.stringify(pageSubtitle))
        .replace(/<\?php echo json_encode\(\$uploadLimits[\s\S]*?\?>/g, JSON.stringify(uploadLimits))
        .replace(/<\?php echo \$pdfOffered === true \? 'true' : 'false'; \?>/g, pdfOffered === true ? 'true' : 'false')
        .replace(/<\?(?:php|=)[\s\S]*?\?>/g, '');
}

function pageHtml(host, motion = false) {
    return `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="tok0"><title>board fixture</title>
<link rel="stylesheet" href="/assets/noticeboard/fonts-selfhost.css">
<link rel="stylesheet" href="/assets/noticeboard/noticeboard.css"></head><body>
<div id="noticeboard-root" style="position:relative; min-height:70vh;"></div>
<script>
  try { localStorage.setItem('pinboard.reducemotion', '${motion === true ? '0' : '1'}'); } catch (e) {}
  window.Babel = { transform: function () { throw new Error('no'); } };
</script>
<script>${host}</script>
${pageSubtitle === '' ? '' : `<script>window.NoticeboardHost.props.boardSubtitle = ${JSON.stringify(pageSubtitle)};</script>`}
${pageWords === null ? '' : `<script>window.NoticeboardHost.words = ${JSON.stringify(pageWords)};</script>`}
${pageTitle === '' ? '' : `<script>window.NoticeboardHost.props.boardTitle = ${JSON.stringify(pageTitle)};</script>`}
${pageCategories === null ? '' : `<script>window.NoticeboardHost.categories = ${JSON.stringify(pageCategories)};</script>`}
${pageColours === null ? '' : `<script>window.NoticeboardHost.props.colours = ${JSON.stringify(pageColours)};</script>`}
<script src="/assets/js/portal.js"></script>
<script src="/assets/vendor/react/react-18.3.1.production.min.js" defer></script>
<script src="/assets/vendor/react/react-dom-18.3.1.production.min.js" defer></script>
<script src="${BUNDLE_PATH}" defer></script>
</body></html>`;
}

// ── The stand-in API ────────────────────────────────────────────────────────
let pageSubtitle = '';    // what the page gives as props.boardSubtitle (index.php: the board's name, or nothing)
let uploadLimits = { maxBytes: 15728640, types: ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'video/mp4', 'video/webm'], label: 'PNG, JPEG, GIF or WebP pictures, or MP4 or WebM video, up to 15 MB' };
let pdfOffered = true;    // index.php: NoticeFiles::pdfAvailable()
let pageWords = null;     // what a test hands the board as host.words (null = none sent: English)
let pageTitle = '';       // what a test hands the board as props.boardTitle ('' = the default)
let pageCategories = null; // what a test hands the board as host.categories (null = none sent)
let pageColours = null;   // what a test hands the board as props.colours (null = none sent, today's look)
const fake = {};
function reset(posters = []) {
    Object.assign(fake, {
        token: 'tok0', n: 0, nextId: 101, posters, list: 'ok', save: 'ok', saveDelay: 0,
        uploadDelay: 0, saves: [], uploads: [], bundle: null, lists: [], allPosters: null, counts: [], restore: 'ok', removed: [],
    });
}
function json(answer, code, payload) {
    answer.writeHead(code, { 'Content-Type': 'application/json' });
    answer.end(JSON.stringify(payload));
}
function rotate() { fake.n += 1; fake.token = `tok${fake.n}`; return { csrfToken: fake.token }; }
async function api(request, answer, pathname) {
    if (pathname === '/api/noticeboard/list') {
        if (fake.list === 'slow') { await sleep(3000); }
        if (fake.list === '503') { answer.writeHead(503, { 'Content-Type': 'text/html' }); answer.end('<h1>Service Unavailable</h1>'); return; }
        if (fake.list === '500') { json(answer, 500, { status: 'error', message: 'boom' }); return; }
        // 📋 #1257 (B2): the editor's own list asks for `?ended=1`; a test may give it a longer list (ended and draft notices).
        fake.lists.push(request.url);
        const wantsAll = new URL(request.url, 'http://x').searchParams.get('ended') === '1';
        json(answer, 200, { status: 'ok', data: (wantsAll === true && fake.allPosters !== null) ? fake.allPosters : fake.posters }); return;
    }
    if (pathname === '/api/noticeboard/qr') {
        answer.writeHead(200, { 'Content-Type': 'image/svg+xml' });
        answer.end('<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"/>'); return;
    }
    if (pathname === '/api/noticeboard/upload') {
        for await (const chunk of request) { void chunk; }
        await sleep(fake.uploadDelay);
        if (request.headers['x-csrf-token'] !== fake.token) { json(answer, 403, { status: 'error', message: 'CSRF check failed' }); return; }
        fake.uploads.push(true);
        json(answer, 201, { status: 'ok', data: { url: '/x.png', mediaType: 'image' }, meta: rotate() }); return;
    }
    if (pathname === '/api/noticeboard/count') {
        let body = '';
        for await (const chunk of request) { body += chunk; }
        if (request.headers['x-csrf-token'] !== fake.token) { json(answer, 403, { status: 'error', message: 'CSRF check failed' }); return; }
        fake.counts.push(JSON.parse(body));
        json(answer, 200, { status: 'ok', data: { counted: true }, meta: rotate() }); return;
    }
    if (pathname === '/api/noticeboard/save') {
        let body = '';
        for await (const chunk of request) { body += chunk; }
        const sent = JSON.parse(body);
        fake.saves.push(sent);
        if (fake.save === 'hang') { return; }
        await sleep(fake.saveDelay);
        if (request.headers['x-csrf-token'] !== fake.token) { json(answer, 403, { status: 'error', message: 'CSRF check failed' }); return; }
        const meta = rotate();
        if (fake.save === '422') { json(answer, 422, { status: 'error', message: 'The title is too long: at most 255 characters.', meta }); return; }
        if (sent.remove !== undefined) { const gone = fake.posters.find((x) => x.id === sent.remove); if (gone !== undefined) { fake.removed.push(gone); fake.posters = fake.posters.filter((x) => x.id !== sent.remove); } json(answer, 200, { status: 'ok', data: { removed: sent.remove, revision: (sent.revision ?? 0) + 1 }, meta }); return; }
        // ↩️ #1257 (B3): Undo posts { restore, revision }; the stand-in brings the notice back, or refuses when a test asks it to.
        if (sent.restore !== undefined) {
            if (fake.restore === '409') { json(answer, 409, { status: 'error', message: 'Someone else changed this notice since it was removed, so it was not put back. Look at the list again.', meta }); return; }
            const back = fake.removed.find((x) => x.id === sent.restore);
            json(answer, 200, { status: 'ok', data: { poster: { ...back, revision: sent.revision + 1 }, restored: sent.restore, message: 'The notice was put back.' }, meta }); return;
        }
        const p = sent.poster;
        const isNew = /^p\d{1,9}$/.test(p.id) === false;
        const poster = { ...p, id: isNew ? `p${fake.nextId++}` : p.id, revision: isNew ? 1 : p.revision + 1 };
        json(answer, 200, { status: 'ok', data: { poster, clientId: p.id }, meta }); return;
    }
    answer.writeHead(404).end('not found');
}

/**
 * A value written into script text that the browser will evaluate. JSON.stringify
 * alone leaves `<`, U+2028 and U+2029 as they are, so those are escaped too.
 */
const jsValue = (v) => JSON.stringify(v).replace(/[<>\u2028\u2029]/g,
    (c) => '\\u' + c.charCodeAt(0).toString(16).padStart(4, '0'));

class Browser {
    constructor(ws) {
        this.ws = ws; this.next = 1; this.waiting = new Map(); this.session = null;
        this.dialogs = []; this.acceptDialogs = true; this.exceptions = [];
        ws.addEventListener('message', (event) => {
            const msg = JSON.parse(event.data);
            if (msg.method === 'Page.javascriptDialogOpening') {
                this.dialogs.push(msg.params.message);
                this.send('Page.handleJavaScriptDialog', { accept: this.acceptDialogs }).catch(() => {});
                return;
            }
            if (msg.method === 'Runtime.exceptionThrown') {
                const d = msg.params?.exceptionDetails ?? {};
                this.exceptions.push(d.exception?.description ?? d.text ?? 'unknown'); return;
            }
            const resolver = this.waiting.get(msg.id);
            if (typeof resolver === 'function') { this.waiting.delete(msg.id); resolver(msg); }
        });
    }
    send(method, params = {}, useSession = true) {
        const id = this.next; this.next += 1;
        const frame = { id, method, params };
        if (useSession === true && this.session !== null) { frame.sessionId = this.session; }
        return new Promise((resolve, reject) => {
            this.waiting.set(id, (msg) => {
                if (msg.error !== undefined) { reject(new Error(`${method}: ${msg.error.message}`)); return; }
                resolve(msg.result);
            });
            this.ws.send(JSON.stringify(frame));
            setTimeout(() => {
                if (this.waiting.has(id) === true) { this.waiting.delete(id); reject(new Error(`${method}: no answer within 20s`)); }
            }, 20000);
        });
    }
    async evaluate(expression) {
        const result = await this.send('Runtime.evaluate', {
            expression: `JSON.stringify((function(){${expression}})())`, returnByValue: true,
        });
        if (result.exceptionDetails !== undefined) {
            throw new Error(`page threw: ${result.exceptionDetails.text} ${result.exceptionDetails.exception?.description ?? ''}`);
        }
        return JSON.parse(result.result.value);
    }
    async waitFor(expression, what) {
        for (let i = 0; i < 100; i += 1) {
            const ok = await this.evaluate(expression).catch(() => false);
            if (ok === true) { return; }
            await sleep(100);
        }
        const seen = await this.evaluate('return document.body.innerText.slice(0, 500);').catch(() => '?');
        throw new Error(`timed out waiting for: ${what}. Page says: ${seen}`);
    }
    async open(url) {
        this.dialogs = []; this.acceptDialogs = true;
        await this.send('Page.navigate', { url });
        await this.waitFor('return document.readyState === "complete" && typeof window.__dcUpdate === "function";', 'the page to load');
    }
    async clickButton(text) {
        // Deferred, so a click that opens a confirm() does not hold the evaluate.
        await this.evaluate(`
            var all = Array.prototype.slice.call(document.querySelectorAll('#noticeboard-root button, #noticeboard-root div'));
            var hit = all.filter(function (e) { return e.textContent.trim() === ${jsValue(text)} && e.offsetParent !== null; }).pop();
            if (!hit) { throw new Error('no control reading ' + ${jsValue(text)}); }
            setTimeout(function () { hit.click(); }, 0);
            return 1;`);
    }
    async type(placeholder, value) {
        await this.evaluate(`
            var el = document.querySelector('input[placeholder=${jsValue(placeholder)}]');
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(el, ${jsValue(value)});
            el.dispatchEvent(new Event('input', { bubbles: true }));
            return 1;`);
    }
    /** A real key press (the browser moves focus for Tab itself, as it does for a person). */
    async key(key, shift = false) {
        const codes = { Tab: 9, Enter: 13, Escape: 27, ' ': 32, ArrowLeft: 37, ArrowUp: 38, ArrowRight: 39, ArrowDown: 40, Home: 36, End: 35 };
        const base = { key, code: key === ' ' ? 'Space' : key, windowsVirtualKeyCode: codes[key] ?? key.charCodeAt(0), modifiers: shift === true ? 8 : 0 };
        const text = (key === 'Enter') ? '\r' : (key === ' ' ? ' ' : undefined);
        await this.send('Input.dispatchKeyEvent', { type: text === undefined ? 'rawKeyDown' : 'keyDown', ...base, ...(text === undefined ? {} : { text }) });
        await this.send('Input.dispatchKeyEvent', { type: 'keyUp', ...base });
        await sleep(60);
    }
    /** axe (the pinned test-only copy) over the board, as it stands. Returns the serious and critical findings, as short lines. */
    async axe(selector = '#noticeboard-root') {
        const src = await readFile(path.join(ROOT, 'tools', 'vendor', 'axe-core', 'axe.min.js'), 'utf8');
        await this.send('Runtime.evaluate', { expression: src });
        const r = await this.send('Runtime.evaluate', {
            expression: `axe.run(document.querySelector(${jsValue(selector)}), { runOnly: ['wcag2a', 'wcag2aa', 'wcag21aa', 'best-practice'], rules: { 'color-contrast': { enabled: false } } }).then(function (res) { return JSON.stringify(res.violations.filter(function (v) { return v.impact === 'serious' || v.impact === 'critical'; }).map(function (v) { return v.id + ' (' + v.impact + ') x' + v.nodes.length + ': ' + v.nodes.slice(0, 2).map(function (n) { return n.target.join(' ').slice(0, 70); }).join(' | '); })); })`,
            awaitPromise: true, returnByValue: true,
        });
        return JSON.parse(r.result.value);
    }
    async openAddDrawer() {
        await this.waitFor('return document.body.innerText.indexOf("Add notice") > -1;', 'the Add button');
        await this.clickButton('+ Add notice');
        await this.waitFor('return !!document.querySelector(\'input[placeholder="Event name"]\');', 'the drawer to open');
    }
    async pin() {
        await this.evaluate(`
            var b = Array.prototype.slice.call(document.querySelectorAll('button')).filter(function (e) {
                return /^(Pin to board|Save changes|Uploading picture…|Saving…)$/.test(e.textContent.trim());
            }).pop();
            b.click(); return 1;`);
    }
}

const TEXT = 'return document.getElementById("noticeboard-root").parentNode.innerText;';
const ALERT = 'var a = Array.prototype.slice.call(document.querySelectorAll("#noticeboard-root [role=alert]")).map(function (e) { return e.textContent.trim(); }); return a.join(" | ");';
const real = (over = {}) => ({
    id: 'p7', revision: 3, title: 'Harvest supper', kicker: 'Church', category: 'Community', schedule: 'weekly', date: '',
    weekday: 6, time: '19:00', location: 'The hall', link: '', mediaType: 'image', image: '', canva: '', thumb: '',
    colorIndex: 0, aspect: '4/5', serif: false, overlay: false, ...over,
});

// Reads the address a QR picture was asked to draw (its `data` parameter) and compares its host and path exactly,
// rather than searching the whole text for a substring, which would also accept an address that merely CONTAINS ours.
function qrPointsAt(src, origin, pathname) {
    try {
        const asked = new URL(src, 'http://x').searchParams.get('data');
        if (asked === null) { return false; }
        const u = new URL(asked);
        return u.origin === origin && u.pathname === pathname;
    } catch (e) { return false; }
}

async function main() {
    if (typeof WebSocket === 'undefined') {
        console.error(`REFUSED: this node (${process.version}) has no global WebSocket.`); process.exit(2);
    }
    const browserPath = BROWSERS.find((p) => existsSync(p) === true);
    if (browserPath === undefined) {
        console.error('REFUSED: no Chromium-family browser found. Set CHROME_PATH to one.'); process.exit(2);
    }
    const host = await hostFromRealPage();
    if (host === null) {
        console.error('REFUSED: web/_apps/noticeboard/index.php has no inline script defining window.NoticeboardHost.');
        process.exit(1);
    }
    reset();
    const work = await mkdtemp(path.join(tmpdir(), 'board-test-'));
    const profile = path.join(work, 'profile');
    await mkdir(profile, { recursive: true });
    const types = { '.js': 'text/javascript', '.css': 'text/css', '.html': 'text/html; charset=utf-8', '.woff2': 'font/woff2' };
    const server = createServer(async (request, answer) => {
        const pathname = new URL(request.url, 'http://x').pathname;
        if (pathname === '/board' || pathname === '/board-motion') {
            answer.writeHead(200, { 'Content-Type': types['.html'] });
            answer.end(pageHtml(host, pathname === '/board-motion')); return;
        }
        if (pathname.startsWith('/api/')) { await api(request, answer, pathname); return; }
        if (pathname === BUNDLE_PATH && fake.bundle !== null) {
            answer.writeHead(200, { 'Content-Type': types['.js'], 'Cache-Control': 'no-store' });
            answer.end(fake.bundle); return;
        }
        const file = path.join(PUBLIC, path.normalize(pathname).replace(/^(\.\.[/\\])+/, ''));
        if (file.startsWith(PUBLIC) === false) { answer.writeHead(403).end('no'); return; }
        try {
            const body = await readFile(file);
            answer.writeHead(200, { 'Content-Type': types[path.extname(file)] ?? 'application/octet-stream', 'Cache-Control': 'no-store' });
            answer.end(body);
        } catch { answer.writeHead(404).end('not found'); }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const base = `http://127.0.0.1:${server.address().port}`;
    const edge = spawn(browserPath, [
        '--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profile}`,
        '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--disk-cache-size=1',
        '--host-resolver-rules=MAP fonts.googleapis.com 127.0.0.1, MAP fonts.gstatic.com 127.0.0.1, MAP unpkg.com 127.0.0.1',
    ], { stdio: 'ignore' });
    const stop = async () => {
        const ended = new Promise((resolve) => { edge.once('exit', resolve); setTimeout(resolve, 5000); });
        try { edge.kill('SIGTERM'); } catch { /* gone */ }
        await ended;
        try { server.closeAllConnections(); server.close(); } catch { /* closed */ }
        for (let i = 0; i < 20; i += 1) {
            try { await rm(work, { recursive: true, force: true }); return; } catch { await sleep(250); }
        }
        console.log(`NOTE: could not remove ${work} - please delete it by hand.`);
    };

    try {
        let wsUrl = null;
        for (let i = 0; i < 200; i += 1) {
            try {
                const chosen = (await readFile(path.join(profile, 'DevToolsActivePort'), 'utf8')).split('\n')[0].trim();
                wsUrl = (await (await fetch(`http://127.0.0.1:${Number.parseInt(chosen, 10)}/json/version`)).json()).webSocketDebuggerUrl;
                break;
            } catch { await sleep(100); }
        }
        if (wsUrl === null) { throw new Error(`the browser never opened its debugging port. Browser: ${browserPath}`); }
        const socket = new WebSocket(wsUrl);
        await new Promise((resolve, reject) => {
            socket.addEventListener('open', resolve);
            socket.addEventListener('error', () => reject(new Error('could not attach to the browser')));
        });
        const b = new Browser(socket);
        const target = await b.send('Target.createTarget', { url: 'about:blank' }, false);
        b.session = (await b.send('Target.attachToTarget', { targetId: target.targetId, flatten: true }, false)).sessionId;
        await b.send('Page.enable'); await b.send('Runtime.enable');
        const size = (width, height = 900) => b.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
        await size(1280);
        const url = `${base}/board`;

        console.log('A. While the list is on its way, nothing that is not from the portal is shown');
        reset([real()]);
        await b.open(url);
        await b.evaluate(`localStorage.setItem('pinboard.posters.v1', JSON.stringify([{ id: 'p1', title: 'Left in this browser', schedule: 'weekly', weekday: 1 }])); return 1;`);
        fake.list = 'slow';
        await b.open(url);
        await sleep(1200);
        let text = await b.evaluate(TEXT);
        check('A1 the page says it is loading', text.includes('Loading the noticeboard'), true);
        check('A2 no demo poster is shown', /Riverside Jazz|Farmers Market|Open Mic/.test(text), false);
        check('A3 nothing kept in this browser is shown', text.includes('Left in this browser'), false);
        check('A4 it does not claim the board is empty', text.includes('No notices pinned yet'), false);
        await b.clickButton('+ Add notice');
        await b.waitFor('return document.body.innerText.indexOf("Wait for the board to finish loading") > -1;', 'the wait message');
        check('A5 Add is held until the board has loaded', await b.evaluate('return document.querySelector(\'input[placeholder="Event name"]\') === null;'), true);
        await b.waitFor(`return document.body.innerText.indexOf('Harvest supper') > -1;`, 'the real notice');
        text = await b.evaluate(TEXT);
        check('A6 the real notice arrives and the loading line goes', [text.includes('Harvest supper'), text.includes('Loading the noticeboard')], [true, false]);
        check('A7 the heading is the organisation\'s name', text.includes('Test Church'), true);

        console.log('B. A list that cannot be loaded');
        for (const mode of ['503', '500']) {
            reset([real()]);
            fake.list = mode;
            await b.open(url);
            await b.waitFor('return document.body.innerText.indexOf("could not be loaded just now") > -1;', `the message for ${mode}`);
            text = await b.evaluate(TEXT);
            check(`B1 ${mode}: the person is told`, text.includes('The noticeboard could not be loaded just now. Reload the page to try again.'), true);
            check(`B2 ${mode}: it does not claim the board is empty`, text.includes('No notices pinned yet'), false);
            await b.openAddDrawer();
            await b.type('Event name', `Added after a ${mode}`);
            await b.pin();
            await b.waitFor('return document.body.innerText.indexOf("Pinned to the board") > -1;', 'the toast');
            check(`B3 ${mode}: a Pin sends exactly one notice and nothing else`, fake.saves.map((x) => [Object.keys(x), x.poster?.title]), [[['poster'], `Added after a ${mode}`]]);
        }

        console.log('C. A new notice has its real number at once');
        reset([]);
        await b.open(url);
        await b.openAddDrawer();
        await b.type('Event name', 'Brand new');
        await b.pin();
        await b.waitFor('return !!document.querySelector(\'[data-card-id="p101"]\');', 'the card with the real id');
        check('C1 the card carries the id the portal gave', await b.evaluate('return !!document.querySelector(\'[data-card-id="p101"]\');'), true);
        check('C2 the browser said which version it was adding (a temporary id)', /^new\d+$/.test(fake.saves[0].poster.id), true);
        check('C3 the person is told it was pinned', (await b.evaluate(TEXT)).includes('Pinned to the board'), true);
        await b.evaluate('window.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape" })); return 1;');
        await b.waitFor('return !document.querySelector(\'input[placeholder="Event name"]\');', 'the drawer to close');
        await b.evaluate('document.querySelector(\'[data-card-id="p101"]\').click(); return 1;');
        await b.waitFor('return document.body.innerText.indexOf("Share") > -1;', 'the notice to open');
        await b.clickButton('QR');
        await b.waitFor('return !!document.querySelector(\'img[alt^="QR code"]\');', 'the QR picture');
        check('C4 the QR code links to the real notice', (await b.evaluate('return document.querySelector(\'img[alt^="QR code"]\').getAttribute("src");')).includes('notice%3Dp101'), true);

        console.log('D. A refused save keeps the typing and says why');
        reset([real()]);
        fake.save = '422';
        await b.open(url);
        await b.waitFor('return document.body.innerText.indexOf("Harvest supper") > -1;', 'the board');
        await b.openAddDrawer();
        await b.type('Event name', 'Keep my words');
        await b.pin();
        await b.waitFor('return document.body.innerText.indexOf("The title is too long") > -1;', 'the refusal');
        check('D1 the refusal is an alert naming the field', await b.evaluate(ALERT), 'The title is too long: at most 255 characters.');
        check('D2 what was typed is still in the box', await b.evaluate('return document.querySelector(\'input[placeholder="Event name"]\').value;'), 'Keep my words');
        check('D3 nothing was added to the board', (await b.evaluate(TEXT)).includes('1 PINNED'), true);
        fake.save = 'ok';
        await b.pin();
        await b.waitFor('return document.body.innerText.indexOf("Pinned to the board") > -1;', 'the second try');
        check('D4 the next valid Pin works, with the token the refusal handed back', [fake.saves.length, fake.saves[1]?.poster.title], [2, 'Keep my words']);
        check('D5 the alert has gone', await b.evaluate(ALERT), '');
        await b.type('Event name', '   ');
        await b.pin();
        await b.waitFor('return document.body.innerText.indexOf("Give the notice a title first") > -1;', 'the empty-title message');
        check('D6 an empty title is explained and nothing is sent', fake.saves.length, 2);

        console.log('E. A picture still uploading');
        reset([real()]);
        fake.uploadDelay = 2000;
        await b.open(url);
        await b.waitFor('return document.body.innerText.indexOf("Harvest supper") > -1;', 'the board');
        await b.openAddDrawer();
        await b.type('Event name', 'With a picture');
        await b.evaluate(`
            var input = document.querySelector('input[type=file]');
            var dt = new DataTransfer(); dt.items.add(new File(['x'], 'a.png', { type: 'image/png' }));
            input.files = dt.files; input.dispatchEvent(new Event('change', { bubbles: true }));
            return 1;`);
        await b.waitFor('return document.body.innerText.indexOf("Uploading picture") > -1;', 'the uploading label');
        check('E1 the Pin button is disabled while it uploads', await b.evaluate(`
            return Array.prototype.slice.call(document.querySelectorAll('button')).filter(function (e) { return e.textContent.trim() === 'Uploading picture…'; }).map(function (e) { return e.disabled; });`), [true]);
        await b.pin();
        await sleep(500);
        check('E2 pressing it sends nothing', fake.saves.length, 0);
        await b.waitFor('return document.body.innerText.indexOf("Pin to board") > -1;', 'the upload to finish');
        await b.pin();
        await b.waitFor('return document.body.innerText.indexOf("Pinned to the board") > -1;', 'the save');
        check('E3 once it has answered, one save carries the uploaded address', fake.saves.map((x) => x.poster.image), ['/x.png']);

        console.log('F. Removing asks first');
        reset([real()]);
        await b.open(url);
        await b.waitFor('return document.body.innerText.indexOf("Harvest supper") > -1;', 'the board');
        await b.clickButton('Manage');
        await b.waitFor('return /on the board \\(/i.test(document.body.innerText);', 'the Manage list');
        b.acceptDialogs = false;
        await b.clickButton('Remove');
        await sleep(900);
        check('F1 the question names the notice and what else it comes off', b.dialogs[0], 'Remove “Harvest supper” from the board? It also comes off the foyer screen and the public website.');
        check('F2 saying no sends nothing', fake.saves.length, 0);
        b.acceptDialogs = true;
        await b.clickButton('Remove');
        await b.waitFor('return !document.querySelector(\'[data-card-id="p7"]\');', 'the card to go');
        check('F3 saying yes sends one removal naming the version on screen', fake.saves, [{ remove: 'p7', revision: 3 }]);
        reset([real()]);
        fake.save = '422';
        await b.open(url);
        await b.waitFor('return document.body.innerText.indexOf("Harvest supper") > -1;', 'the board');
        await b.clickButton('Manage');
        await b.waitFor('return /on the board \\(/i.test(document.body.innerText);', 'the Manage list');
        await b.clickButton('Remove');
        await b.waitFor('return document.body.innerText.indexOf("The title is too long") > -1;', 'the refused removal');
        check('F4 a refused removal leaves the notice on screen', await b.evaluate('return !!document.querySelector(\'[data-card-id="p7"]\');'), true);

        console.log('G. A text poster is readable on a wide screen');
        const measure = async (width) => {
            await size(width);
            reset([real({ title: 'Harvest supper' })]);
            fake.bundle = fake.pendingBundle ?? null;
            await b.open(url);
            await b.waitFor('return !!document.querySelector(\'[data-card-id="p7"]\');', 'the poster');
            await sleep(400);
            return b.evaluate(`
                // The deepest element holding exactly the title, then up to the one that sets the size.
                var t = Array.prototype.slice.call(document.querySelectorAll('[data-card-id="p7"] *')).filter(function (e) { return e.textContent.trim() === 'Harvest supper'; }).pop();
                while (t && t.style.fontSize === '') { t = t.parentElement; }
                return parseFloat(getComputedStyle(t).fontSize);`);
        };
        fake.pendingBundle = null;
        const at1440 = await measure(1440);
        check(`G1 title is at least 20px at 1440 (measured ${at1440})`, at1440 >= 20, true);
        const at1920 = await measure(1920);
        check(`G2 title is at least 20px at 1920 (measured ${at1920})`, at1920 >= 20, true);
        const at390 = await measure(390);
        const current = await readFile(BUNDLE_FILE, 'utf8');
        const before = current.split('padding:8%; box-shadow:inset').join('padding:8cqw; box-shadow:inset');
        if (before === current) { throw new Error('the padding hand-edit is not in the bundle'); }
        fake.pendingBundle = before;
        const old390 = await measure(390);
        const old1920 = await measure(1920);
        fake.pendingBundle = null;
        check(`G3 at 390 the title is not smaller than before the edit (${at390} against ${old390})`, at390 >= old390, true);
        check(`G4 without the edit the title at 1920 is smaller (premise: ${old1920})`, old1920 < at1920, true);
        await size(1280);

        console.log('H. A save that never answers');
        reset([real()]);
        fake.save = 'hang';
        await b.open(url);
        await b.waitFor('return document.body.innerText.indexOf("Harvest supper") > -1;', 'the board');
        await b.evaluate('window.NoticeboardHost.timeoutMs = 800; return 1;');
        await b.openAddDrawer();
        await b.type('Event name', 'Into the void');
        await b.pin();
        await b.waitFor('return document.body.innerText.indexOf("did not answer in time") > -1;', 'the timeout message');
        check('H1 the person is told it may or may not have been saved', await b.evaluate(ALERT), 'The server did not answer in time. The change may or may not have been saved: reload the page to check before trying again.');
        check('H2 the typing is still there', await b.evaluate('return document.querySelector(\'input[placeholder="Event name"]\').value;'), 'Into the void');

        console.log('I. A regenerated bundle that lost the per-notice save fails loudly');
        reset([real()]);
        const lost = current.split("typeof host.savePoster === 'function'").join('false');
        if (lost === current) { throw new Error('the savePoster hand-edit is not in the bundle'); }
        fake.bundle = lost;
        await b.open(url);
        await b.waitFor('return document.body.innerText.indexOf("Harvest supper") > -1;', 'the board');
        await b.evaluate(`localStorage.removeItem('pinboard.posters.v1'); return 1;`);
        await b.openAddDrawer();
        await b.type('Event name', 'Nowhere to go');
        await b.pin();
        await b.waitFor('return document.body.innerText.indexOf("cannot save changes") > -1;', 'the refusal from the host');
        check('I1 the host says this copy cannot save', (await b.evaluate(TEXT)).includes('This copy of the board cannot save changes. Reload the page.'), true);
        check('I2 nothing was sent', fake.saves, []);
        check('I3 nothing was kept in this browser instead', await b.evaluate(`return localStorage.getItem('pinboard.posters.v1');`), null);
        fake.bundle = null;

        console.log('J. The end of a day, the top bar, the form, the footer and the chips');
        const day = (offset) => b.evaluate(`var d = new Date(); d.setDate(d.getDate() + (${offset})); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');`);
        reset([
            real({ schedule: 'once', weekday: null, date: await day(0), time: '00:00' }),
            real({ id: 'p8', title: 'Yesterday', category: 'Music', schedule: 'once', weekday: null, date: await day(-1), time: '23:59' }),
            real({ id: 'p9', title: 'Choir', category: 'Music' }),
        ]);
        await b.open(url);
        await b.waitFor(`return document.body.innerText.indexOf('Choir') > -1;`, 'the notices');
        check('J1 a one-off notice is still up on its own day, after its time has passed', await b.evaluate('return !!document.querySelector(\'[data-card-id="p7"]\');'), true);
        check('J2 and down the day after', await b.evaluate('return !!document.querySelector(\'[data-card-id="p8"]\');'), false);
        check('J3 the footer links go to the portal\'s privacy page and support address',
            await b.evaluate(`return Array.prototype.slice.call(document.querySelectorAll('#noticeboard-root a')).filter(function (a) { return /^(Privacy|Contact)$/.test(a.textContent.trim()); }).map(function (a) { return a.textContent.trim() + ' ' + a.getAttribute('href'); });`),
            ['Privacy /privacy', 'Contact mailto:office@example.test']);
        check('J4 there is no Terms of use link that goes nowhere', (await b.evaluate(TEXT)).includes('Terms of use'), false);
        // An outside stylesheet can arrive as a <link> or as an @import, and the
        // @import can sit in the template's own <style> as well as in the file.
        const outsideImport = /@import\s*(?:url\(\s*)?['"]?\s*(?:https?:)?\/\//i;
        const templateLine = (await readFile(BUNDLE_FILE, 'utf8')).match(/^  var TEMPLATE = (".*");$/m);
        check('J5 neither the template nor the page asks for an outside stylesheet or font', [
            templateLine !== null && outsideImport.test(JSON.parse(templateLine[1])) === false,
            templateLine !== null && /googleapis|gstatic/.test(JSON.parse(templateLine[1])) === false,
            await b.evaluate(`return Array.prototype.slice.call(document.querySelectorAll('link')).filter(function (l) { return /googleapis|gstatic/.test(l.href); }).length;`),
            outsideImport.test(await b.evaluate(`return Array.prototype.slice.call(document.querySelectorAll('style')).map(function (e) { return e.textContent; }).join('\\n');`)),
        ], [true, true, 0, false]);
        check('J6 the stylesheet file imports nothing from outside either', outsideImport.test(await readFile(path.join(PUBLIC, 'assets', 'noticeboard', 'noticeboard.css'), 'utf8')), false);
        await size(390, 844);
        await sleep(500);
        const gap = await b.evaluate(`
            var chip = Array.prototype.slice.call(document.querySelectorAll('#noticeboard-root div')).filter(function (e) { return /^All$/i.test(e.textContent.trim()) && e.textContent.trim().length < 12 && e.getBoundingClientRect().top < 400; }).pop();
            var cork = Array.prototype.slice.call(document.querySelectorAll('#noticeboard-root div')).filter(function (e) { return /17px/.test(e.style.boxShadow); })[0];
            return Math.round(cork.getBoundingClientRect().top - 17 - chip.getBoundingClientRect().bottom);`);
        check(`J7 at 390 the corkboard frame starts below the filter chips (gap ${gap}px)`, gap >= 0, true);
        for (const [width, height] of [[1440, 900], [390, 844]]) {
            await size(width, height);
            await b.open(url);
            await b.waitFor(`return document.body.innerText.indexOf('Choir') > -1;`, 'the notices');
            // The portal's own top bar: fixed at the top at z-index 1020 (portal.css).
            await b.evaluate(`var bar = document.createElement('div'); bar.id = 'fixture-bar'; bar.style.cssText = 'position:fixed;top:0;left:0;right:0;height:64px;z-index:1020;'; document.body.appendChild(bar); return 1;`);
            await b.openAddDrawer();
            await sleep(700);
            check(`J8 ${width}px: the top of the drawer is above the portal's top bar`, await b.evaluate(`
                var e = document.elementFromPoint(window.innerWidth - 40, 26); return e !== null && e.id !== 'fixture-bar';`), true);
            if (width === 1440) {
                check('J9 the file picker offers only what the portal accepts', await b.evaluate(`return document.querySelector('input[type=file]').accept;`), 'image/png,image/jpeg,image/gif,image/webp,video/mp4,video/webm');
                text = await b.evaluate(TEXT);
                check('J10 the form says where an uploaded picture is kept', [text.includes('Uploaded pictures are stored on this portal.'), text.includes('saved in this browser')], [true, false]);
                check('J11 the title box stops at the length the portal accepts', await b.evaluate(`return document.querySelector('input[placeholder="Event name"]').maxLength;`), 255);
            }
        }
        await size(1280);

        console.log('K. A save still on its way cannot be answered into a different form');
        // Every case: the answer is held for 2.5s, and something else is tried meanwhile.
        const TITLE = 'return (document.querySelector(\'input[placeholder="Event name"]\') || {}).value;';
        const ready = async (posters) => {
            reset(posters);
            fake.saveDelay = 2500;
            await b.open(url);
            await b.waitFor(posters.length > 0 ? `return document.body.innerText.indexOf('Choir') > -1;` : 'return document.body.innerText.indexOf("Loading the noticeboard") === -1;', 'the board');
            await sleep(400);
        };
        const inFlight = () => b.waitFor('return document.body.innerText.indexOf("Saving…") > -1;', 'the save to be on its way');
        const answered = async () => { await b.waitFor('return document.body.innerText.indexOf("Saving…") === -1;', 'the answer'); fake.saveDelay = 0; await sleep(300); };

        // K1: Add during the save of a new notice.
        await ready([]);
        await b.openAddDrawer();
        await b.type('Event name', 'Alpha');
        await b.pin();
        await inFlight();
        await b.clickButton('+ Add notice');
        await sleep(400);
        check('K1a pressing Add while a notice is saving is refused, with the reason', (await b.evaluate(TEXT)).includes('Wait for the notice to finish saving'), true);
        // If Add had opened a blank form, the next notice would be typed into it now, before the answer.
        const openedBlank = (await b.evaluate(TITLE)) === '';
        if (openedBlank === true) { await b.type('Event name', 'Beta'); }
        await answered();
        if (openedBlank === false) {
            await b.clickButton('+ Add notice');
            await sleep(400);
            await b.type('Event name', 'Beta');
        }
        await b.pin();
        await b.waitFor('return !!document.querySelector(\'[data-card-id="p102"]\') || !!document.querySelector(\'[data-card-id="p101"]\') && document.body.innerText.indexOf("Beta") > -1;', 'the second save');
        await sleep(500);
        check('K1b the next notice is sent as a new notice, not as a change to the first', fake.saves.map((x) => [x.poster.title, /^p\d+$/.test(x.poster.id), x.poster.revision]), [['Alpha', false, undefined], ['Beta', false, undefined]]);

        // K2: opening another notice for editing during the save of an edit.
        await ready([real({ title: 'Choir' }), real({ id: 'p9', title: 'Gamma', revision: 5 })]);
        const edit = async (title) => b.evaluate(`
            var btn = Array.prototype.slice.call(document.querySelectorAll('#noticeboard-root div')).filter(function (e) {
                return e.textContent.trim() === 'Edit' && e.children.length === 0 && e.parentElement.textContent.indexOf(${jsValue(title)}) > -1;
            })[0];
            if (!btn) { throw new Error('no Edit beside ' + ${jsValue(title)}); }
            btn.click(); return 1;`);
        await b.clickButton('Manage');
        await b.waitFor('return /on the board \\(/i.test(document.body.innerText);', 'the Manage list');
        await edit('Choir');
        await sleep(400);
        check('K2a premise: the first notice is open for editing', await b.evaluate(TITLE), 'Choir');
        await b.type('Event name', 'Choir practice');
        await b.clickButton('Save changes');
        await inFlight();
        await edit('Gamma');
        await sleep(400);
        check('K2b opening another notice while one is saving is refused', [await b.evaluate(TITLE), (await b.evaluate(TEXT)).includes('Wait for the notice to finish saving')], ['Choir practice', true]);
        await answered();
        await edit('Gamma');
        await sleep(400);
        check('K2c once the answer is in, it opens', await b.evaluate(TITLE), 'Gamma');
        check('K2d and only the first notice was changed', fake.saves.map((x) => [x.poster.id, x.poster.title]), [['p7', 'Choir practice']]);

        // K3: carrying on typing during the save, then pressing Add before the answer.
        await ready([]);
        await b.openAddDrawer();
        await b.type('Event name', 'Alpha');
        await b.pin();
        await inFlight();
        await b.type('Event name', 'Alpha, with cake');
        await b.clickButton('+ Add notice');
        await sleep(400);
        check('K3a what is typed while the notice is saving is not thrown away by Add', await b.evaluate(TITLE), 'Alpha, with cake');
        await answered();
        check('K3b after the answer the form is a change to the notice just stored', [await b.evaluate(TITLE), (await b.evaluate(TEXT)).includes('Save changes')], ['Alpha, with cake', true]);
        await b.clickButton('Save changes');
        await b.waitFor('return document.body.innerText.indexOf("Changes saved") > -1;', 'the second save');
        check('K3c saving it sends a change to that notice at its new revision', fake.saves.map((x) => [x.poster.id.replace(/^new\d+$/, 'new'), x.poster.title, x.poster.revision]), [['new', 'Alpha', undefined], ['p101', 'Alpha, with cake', 1]]);

        console.log('L. A picture still uploading when a different notice is opened');
        const choose = async () => {
            await b.evaluate(`
                var input = document.querySelector('input[type=file]');
                var dt = new DataTransfer(); dt.items.add(new File(['x'], 'a.png', { type: 'image/png' }));
                input.files = dt.files; input.dispatchEvent(new Event('change', { bubbles: true }));
                return 1;`);
            await b.waitFor('return document.body.innerText.indexOf("Uploading picture") > -1;', 'the uploading label');
        };
        const uploadAnswered = async () => {
            for (let i = 0; i < 100 && fake.uploads.length === 0; i += 1) { await sleep(100); }
            await sleep(600);
        };
        // L1: from one notice's form to another notice's form.
        reset([real({ title: 'Choir' }), real({ id: 'p9', title: 'Gamma', revision: 5 })]);
        fake.uploadDelay = 2500;
        await b.open(url);
        await b.waitFor(`return document.body.innerText.indexOf('Choir') > -1;`, 'the board');
        await b.clickButton('Manage');
        await b.waitFor('return /on the board \\(/i.test(document.body.innerText);', 'the Manage list');
        await edit('Choir');
        await sleep(400);
        await choose();
        check('L1a premise: the upload has not answered yet', fake.uploads.length, 0);
        await edit('Gamma');
        await sleep(400);
        check('L1b premise: the other notice is now open', await b.evaluate(TITLE), 'Gamma');
        await uploadAnswered();
        check('L1c the upload did answer', fake.uploads.length, 1);
        check('L1d the person is told the picture was not added here', (await b.evaluate(ALERT)).includes('was for a different notice, so it has not been added here'), true);
        await b.clickButton('Save changes');
        await b.waitFor('return document.body.innerText.indexOf("Changes saved") > -1;', 'the save of the other notice');
        check('L1e the other notice is saved without that picture', fake.saves.map((x) => [x.poster.id, x.poster.title, x.poster.image]), [['p9', 'Gamma', '']]);
        // L2: from a new notice to a second new notice.
        reset([]);
        fake.uploadDelay = 2500;
        await b.open(url);
        await b.openAddDrawer();
        await b.type('Event name', 'First');
        await choose();
        await b.clickButton('+ Add notice');
        // 📝 #1257 (B2, item 12): the form holds typing, so Add asks first; the person says discard.
        await b.waitFor('return !!document.querySelector("[data-discard-dialog]");', 'the discard question');
        await b.evaluate('document.querySelector("[data-discard-notice]").click(); return 1;');
        await sleep(400);
        check('L2a premise: a fresh form is open while the upload is out', [await b.evaluate(TITLE), fake.uploads.length], ['', 0]);
        await b.type('Event name', 'Second');
        await uploadAnswered();
        await b.pin();
        await b.waitFor('return document.body.innerText.indexOf("Pinned to the board") > -1;', 'the second notice to save');
        check('L2b the second new notice does not get the first one\'s picture', fake.saves.map((x) => [x.poster.title, x.poster.image]), [['Second', '']]);
        // M (#1257): the address a notice is shared at comes from the portal when it offers one.
        console.log('M. The share link and QR use the address the portal gave, and the note says who can open it');
        reset([real({ id: 'p7', share: { url: 'https://public.example.test/notice/7', isPublic: true } }),
               real({ id: 'p8', title: 'Members only', share: { url: 'https://portal.example.test/noticeboard?notice=p8', isPublic: false } })]);
        await b.open(url);
        await b.waitFor('return document.body.innerText.indexOf("Harvest supper") > -1;', 'the board');
        await b.evaluate('document.querySelector(\'[data-card-id="p7"]\').click(); return 1;');
        await b.waitFor('return document.body.innerText.indexOf("Share") > -1;', 'the notice to open');
        await b.clickButton('QR');
        await b.waitFor('return !!document.querySelector(\'img[alt^="QR code"]\');', 'the QR picture');
        check('M1 a public notice\'s QR picture carries the PUBLIC address, not this page\'s',
            qrPointsAt(await b.evaluate('return document.querySelector(\'img[alt^="QR code"]\').getAttribute("src");'), 'https://public.example.test', '/notice/7'), true);
        check('M2 and the line under it is the plain one', (await b.evaluate(TEXT)).includes('Scan to open this notice'), true);
        await b.evaluate('window.__copied = null; navigator.share = undefined; try { Object.defineProperty(navigator, "clipboard", { value: { writeText: function (t) { window.__copied = t; return Promise.resolve(); } }, configurable: true }); } catch (e) {} return 1;');
        await b.clickButton('Share');
        await sleep(300);
        check('M3 Share copies the public address', await b.evaluate('return window.__copied;'), 'https://public.example.test/notice/7');
        await b.evaluate('window.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape" })); return 1;');
        await sleep(300);
        await b.evaluate('document.querySelector(\'[data-card-id="p8"]\').click(); return 1;');
        await b.waitFor('return document.body.innerText.indexOf("Share") > -1;', 'the members-only notice to open');
        await b.clickButton('QR');
        await b.waitFor('return !!document.querySelector(\'img[alt^="QR code"]\');', 'the QR picture');
        check('M4 a members-only notice says only signed-in members can open the link',
            (await b.evaluate(TEXT)).includes('Only signed-in members can open this link. Anyone else will be asked to sign in.'), true);
        check('M5 and its QR picture carries the portal\'s own address',
            decodeURIComponent((await b.evaluate('return document.querySelector(\'img[alt^="QR code"]\').getAttribute("src");'))).includes('https://portal.example.test/noticeboard?notice=p8'), true);
        // Without a share answer the board does what it always did.
        reset([real({ id: 'p7' })]);
        await b.open(url);
        await b.waitFor('return document.body.innerText.indexOf("Harvest supper") > -1;', 'the board');
        await b.evaluate('document.querySelector(\'[data-card-id="p7"]\').click(); return 1;');
        await b.waitFor('return document.body.innerText.indexOf("Share") > -1;', 'the notice to open');
        await b.clickButton('QR');
        await b.waitFor('return !!document.querySelector(\'img[alt^="QR code"]\');', 'the QR picture');
        check('M6 with no share address from the portal, the QR picture links to this page with ?notice= (the old behaviour)',
            decodeURIComponent((await b.evaluate('return document.querySelector(\'img[alt^="QR code"]\').getAttribute("src");'))).includes('/board?notice=p7'), true);
        check('M7 and the line under it is the plain one', (await b.evaluate(TEXT)).includes('Scan to open this notice'), true);

        // N (#1257, P0b): closing an opened notice must not flash the screen.
        console.log('N. Closing an opened notice does not snap back before it is removed');
        // Every element animated while closing is watched frame by frame until it leaves the page.
        // An animation without fill:'forwards' jumps back to its normal look (opacity 1) the moment it
        // ends, so the backdrop or the poster would RISE again before removal: that is the flash.
        const closeAndSample = async (page, label) => {
            reset([real({ id: 'p7' })]);
            await b.open(page);
            await b.waitFor('return document.body.innerText.indexOf("Harvest supper") > -1;', 'the board');
            await b.evaluate('document.querySelector(\'[data-card-id="p7"]\').click(); return 1;');
            await b.waitFor('return document.body.innerText.indexOf("Share") > -1;', 'the notice to open');
            await sleep(1500);
            await b.evaluate(`
                window.__watched = []; window.__log = []; window.__watching = false;
                var orig = Element.prototype.animate;
                Element.prototype.animate = function () {
                    if (window.__watching && window.__watched.indexOf(this) < 0) { window.__watched.push(this); window.__log.push([]); }
                    return orig.apply(this, arguments);
                };
                window.__watching = true;
                window.__timer = setInterval(function () {
                    window.__watched.forEach(function (el, i) {
                        if (el.isConnected) { window.__log[i].push(parseFloat(getComputedStyle(el).opacity)); }
                    });
                }, 8);
                window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
                return 1;`);
            await b.waitFor('return window.__watched.length > 0 && window.__watched.every(function (e) { return !e.isConnected; });', 'the opened view to be removed');
            await sleep(100);
            const logs = await b.evaluate('clearInterval(window.__timer); return window.__log;');
            let worstRise = 0; let lowestSeen = 1;
            for (const series of logs) {
                for (let i = 1; i < series.length; i += 1) { worstRise = Math.max(worstRise, series[i] - series[i - 1]); }
                if (series.length > 0) { lowestSeen = Math.min(lowestSeen, series[series.length - 1]); }
            }
            check(`N ${label}: something was watched`, logs.length > 0 && logs.every((s) => s.length > 3), true);
            check(`N ${label}: no watched layer ever gets MORE visible while closing (no flash)`, worstRise <= 0.02, true);
            check(`N ${label}: the last frame before removal is at the end look, not snapped back`, lowestSeen <= 0.25, true);
        };
        await closeAndSample(`${base}/board`, 'reduced motion');
        await closeAndSample(`${base}/board-motion`, 'full motion');

        // P (#1257, PV): a YouTube or Vimeo notice shows its picture on the card and plays in a frame when opened.
        console.log('P. A YouTube notice: picture on the card, player in the opened view');
        const YT = 'https://www.youtube-nocookie.com/embed/wFhlwVMb9wY?rel=0&playsinline=1';
        const video = (over = {}) => real({ id: 'p7', title: 'Harvest film', mediaType: 'canva', canva: YT, thumb: '/assets/images/icon.svg',
            videoSite: 'YouTube', videoUrl: 'https://www.youtube.com/watch?v=wFhlwVMb9wY', aspect: '4/3', ...over });
        reset([video()]);
        await b.open(`${base}/board`);
        await b.waitFor('return !!document.querySelector(\'[data-card-id="p7"]\');', 'the board');
        await sleep(500);
        check('P1 the card shows the video\'s picture, not a blank', await b.evaluate('var c = document.querySelector(\'[data-card-id="p7"]\'); var i = c ? c.querySelector("img") : null; return i ? i.getAttribute("src") : null;'), '/assets/images/icon.svg');
        check('P2 the card wears YouTube\'s name, not Canva\'s', await b.evaluate('var c = document.querySelector(\'[data-card-id="p7"]\'); return [c.innerText.indexOf("YOUTUBE") > -1, c.innerText.indexOf("CANVA") > -1];'), [true, false]);
        check('P3 and carries no live player on the card', await b.evaluate('return document.querySelector(\'[data-card-id="p7"] iframe\') === null;'), true);
        await b.evaluate('document.querySelector(\'[data-card-id="p7"]\').click(); return 1;');
        await b.waitFor('return document.body.innerText.indexOf("Watch on YouTube") > -1;', 'the notice to open');
        const frame = await b.evaluate('var f = document.querySelector("#noticeboard-root iframe"); return f ? [f.getAttribute("src"), f.getAttribute("allow"), f.getAttribute("referrerpolicy"), f.getAttribute("title")] : null;');
        check('P4 the opened view frames the privacy-enhanced player, with a title and the permissions a player needs',
            frame, [YT, 'autoplay; encrypted-media; picture-in-picture; fullscreen', 'strict-origin-when-cross-origin', 'Harvest film']);
        check('P5 the button says where it goes', (await b.evaluate(TEXT)).includes('Watch on YouTube'), true);
        // No picture (a Vimeo look-up that failed): a plain card, still no live player.
        reset([video({ thumb: '', videoSite: 'Vimeo', canva: 'https://player.vimeo.com/video/76979871?dnt=1' })]);
        await b.open(`${base}/board`);
        await b.waitFor('return !!document.querySelector(\'[data-card-id="p7"]\');', 'the board');
        await sleep(500);
        check('P6 a video notice with no picture shows no frame on its card', await b.evaluate('return [document.querySelector(\'[data-card-id="p7"] iframe\') === null, document.querySelector(\'[data-card-id="p7"]\').innerText.indexOf("VIMEO") > -1];'), [true, true]);

        // Q (#1257, PV fixes): editing a video notice. The form speaks of a video link and shows the
        // watch address; a picture uploaded over it replaces the video instead of being thrown away.
        console.log('Q. Editing a video notice');
        const editNotice = async (title) => b.evaluate(`
            var btn = Array.prototype.slice.call(document.querySelectorAll('#noticeboard-root div')).filter(function (e) {
                return e.textContent.trim() === 'Edit' && e.children.length === 0 && e.parentElement.textContent.indexOf(${jsValue(title)}) > -1;
            })[0];
            if (!btn) { throw new Error('no Edit beside ' + ${jsValue(title)}); }
            btn.click(); return 1;`);
        const openVideoForEdit = async () => {
            reset([video()]);
            await b.open(`${base}/board`);
            await b.waitFor('return !!document.querySelector(\'[data-card-id="p7"]\');', 'the board');
            await b.clickButton('Manage');
            await b.waitFor('return /on the board \\(/i.test(document.body.innerText);', 'the Manage list');
            await editNotice('Harvest film');
            await sleep(400);
        };
        await openVideoForEdit();
        const formText = await b.evaluate(TEXT);
        check('Q1 the form says it is a video link, not a Canva design', [formText.includes('Video link (YouTube or Vimeo)'), formText.includes('Canva design')], [true, false]);
        check('Q2 the box shows the original watch address, not the player address',
            await b.evaluate('return Array.prototype.slice.call(document.querySelectorAll("input")).map(function (i) { return i.value; }).filter(function (v) { return /youtube/.test(v); });'),
            ['https://www.youtube.com/watch?v=wFhlwVMb9wY']);
        await b.evaluate(`
            var input = document.querySelector('input[type=file]');
            var dt = new DataTransfer(); dt.items.add(new File(['x'], 'a.png', { type: 'image/png' }));
            input.files = dt.files; input.dispatchEvent(new Event('change', { bubbles: true }));
            return 1;`);
        await b.waitFor('return document.body.innerText.indexOf("Pin to board") > -1 || document.body.innerText.indexOf("Save changes") > -1;', 'the upload to finish');
        await sleep(500);
        await b.clickButton('Save changes');
        await b.waitFor('return document.body.innerText.indexOf("Changes saved") > -1;', 'the save');
        const sent = fake.saves[0]?.poster ?? {};
        check('Q3 a picture uploaded over a video notice is what is saved: the picture, no Canva or video left',
            [sent.image, sent.mediaType, sent.canva || '', sent.canvaCode || ''], ['/x.png', 'image', '', '']);

        // R (#1257, PS / PS-2): a notice with a richer schedule. The server's words and next date are
        // used as sent; the form shows a plain-English summary and a link instead of the simple choices.
        console.log('R. Richer schedules');
        const rich = (over = {}) => real({ id: 'p8', title: 'Choir practice', schedule: 'rule', whenLabel: 'Every Sunday at 10:00',
            nextAt: '2099-01-04T10:00:00', ...over });
        const openForEdit = async (poster) => {
            reset([poster]);
            await b.open(`${base}/board`);
            await b.waitFor(`return !!document.querySelector('[data-card-id="${poster.id}"]');`, 'the board');
            await b.clickButton('Manage');
            await b.waitFor('return /on the board \\(/i.test(document.body.innerText);', 'the Manage list');
            await editNotice(poster.title);
            await sleep(400);
        };
        reset([rich()]);
        await b.open(`${base}/board`);
        await b.waitFor('return !!document.querySelector(\'[data-card-id="p8"]\');', 'the board');
        check('R1 the card shows the words the server sent', (await b.evaluate('return document.querySelector(\'[data-card-id="p8"]\').innerText;')).includes('Every Sunday at 10:00'), true);
        await openForEdit(rich());
        const rt = await b.evaluate(TEXT);
        check('R2 a rich notice\'s form shows its summary and no simple date or time choices',
            [rt.includes('Every Sunday at 10:00'), await b.evaluate('return document.querySelectorAll("[data-schedule-summary]").length;'), await b.evaluate('return document.querySelectorAll("input[type=date]").length;')], [true, 1, 0]);
        check('R3 and offers a link to the full schedule page', await b.evaluate('var a = document.querySelector("[data-schedule-link]"); return a ? a.getAttribute("href") : null;'), '/noticeboard/schedule?notice=8');
        await b.clickButton('Save changes');
        await b.waitFor('return document.body.innerText.indexOf("Changes saved") > -1;', 'the save');
        check('R4 saving it sends the rich choice back, so the server keeps the stored schedule', fake.saves[0]?.poster?.schedule, 'rule');
        await openForEdit(real({ id: 'p9', title: 'Simple one', schedule: 'once', date: '2099-03-01', time: '10:00' }));
        check('R5 a simple notice keeps its date box, with the link to richer choices',
            [await b.evaluate('return document.querySelectorAll("input[type=date]").length;'), await b.evaluate('return document.querySelectorAll("[data-schedule-link]").length;'), await b.evaluate('return document.querySelectorAll("[data-schedule-summary]").length;')], [1, 1, 0]);
        // ── K. A board's own colours (#1257, P6: hand-edits 26 and 27) ──────────────────────────
        const look = `var root = document.querySelector('#noticeboard-root div[style*="100vh"]');
            var h = Array.prototype.slice.call(document.querySelectorAll('#noticeboard-root div')).filter(function (e) { return e.children.length <= 1 && e.textContent.trim() === 'Test Church'; })[0];
            var add = Array.prototype.slice.call(document.querySelectorAll('#noticeboard-root *')).filter(function (e) { return e.children.length <= 1 && e.textContent.trim() === 'All' && /999px/.test(e.getAttribute('style') || ''); })[0];
            return { wall: root ? getComputedStyle(root).backgroundColor : null, heading: h ? getComputedStyle(h).color : null, add: add ? getComputedStyle(add).backgroundColor : null, addText: add ? getComputedStyle(add).color : null };`;
        const usual = { wall: 'rgb(36, 28, 20)', heading: 'rgb(241, 231, 212)', add: 'rgb(232, 201, 138)', addText: 'rgb(28, 21, 12)' };
        pageColours = null;
        reset([real({ id: 'k1', title: 'Colour notice' })]);
        await b.open(`${base}/board`);
        await b.waitFor('return !!document.querySelector(\'[data-card-id="k1"]\');', 'the board');
        check('K1 with no colours sent the board looks exactly as it always did', await b.evaluate(look), usual);
        pageColours = { wall: '#102030', heading: '#ffeedd', accent: '#2f7fd0', text: '#aabbcc', accentOn: '#ffffff' };
        await b.open(`${base}/board`);
        await b.waitFor('return !!document.querySelector(\'[data-card-id="k1"]\');', 'the board');
        check('K2 chosen colours are used: wall, heading, and the chosen filter chip with the writing on it',
            await b.evaluate(look), { wall: 'rgb(16, 32, 48)', heading: 'rgb(255, 238, 221)', add: 'rgb(47, 127, 208)', addText: 'rgb(255, 255, 255)' });
        pageColours = { wall: '#fff;}body{', heading: 'red', accent: 'url(x)', text: '#ABCDEF', accentOn: 'expression(1)' };
        await b.open(`${base}/board`);
        await b.waitFor('return !!document.querySelector(\'[data-card-id="k1"]\');', 'the board');
        check('K3 anything that is not exactly # and six lower-case digits is ignored by the script itself: today\'s colours', await b.evaluate(look), usual);
        pageColours = null;

        // ── S. #1257 B2: hand-edits 28 to 37 ───────────────────────────────────────────────────
        console.log('S. Board script, part 1: subtitle, new tab, narrow screens, drawer list, discard, uploads, drafts, details');
        const drawn = (id) => b.waitFor(`return !!document.querySelector('[data-card-id="${id}"]');`, 'the board');
        pageSubtitle = 'Youth board';
        reset([real({ id: 's1', title: 'Quiz night', kicker: 'Youth' })]);
        await b.open(`${base}/board`); await drawn('s1');
        check('S1 the board\'s own name shows as the subtitle', (await b.evaluate(TEXT)).toLowerCase().includes('youth board'), true);
        pageSubtitle = '';
        // New tab: every window.open records its features; the event page is a visible new-tab link.
        reset([real({ id: 's2', title: 'Fete', link: 'https://events.example.test/fete', eventSite: 'example.test' })]);
        await b.open(`${base}/board`); await drawn('s2');
        await b.evaluate(`window.__opens = []; window.open = function (u, t, f) { window.__opens.push([u, t, f]); return null; }; document.querySelector('[data-card-id="s2"]').click(); return 1;`);
        await b.waitFor('return document.body.innerText.indexOf("Fete") > -1;', 'the notice to open');
        const evLink = await b.evaluate(`var a = document.querySelector('[data-event-link]'); return a ? [a.target, a.rel, a.textContent.indexOf('opens in a new tab') > -1] : null;`);
        check('S2 the event page button opens a new tab, with no handle back, and says so', evLink === null ? null : [evLink[0], evLink[1].includes('noopener'), evLink[1].includes('noreferrer'), evLink[2]], ['_blank', true, true, true]);
        // Narrow screens: page scrolls instead of a locked 100vh frame; columns never exceed the screen.
        await size(390, 700);
        await b.open(`${base}/board`); await drawn('s2');
        check('S3 on a phone the page scrolls and nothing is wider than the screen', await b.evaluate(`return document.documentElement.scrollWidth <= window.innerWidth + 1;`), true);
        await size(1280);
        // Drawer lists ended and draft notices (loaded with ?ended=1).
        fake.lists = [];
        reset([real({ id: 's3', title: 'Live one' })]);
        fake.allPosters = [real({ id: 's3', title: 'Live one' }), real({ id: 's4', title: 'Old one', ended: true }), real({ id: 's5', title: 'Hidden draft', draft: true })];
        await b.open(`${base}/board`); await drawn('s3');
        await b.openAddDrawer();
        await b.waitFor('return !!document.querySelector("[data-ended-mark]");', 'the drawer list');
        check('S4 the drawer asks for ended notices too and marks them, and marks drafts',
            [fake.lists.some((u) => u.includes('ended=1')), (await b.evaluate(TEXT)).includes('Old one'), !!(await b.evaluate('return document.querySelector("[data-draft-mark]") !== null;'))], [true, true, true]);
        // Discard question.
        await b.evaluate("window.PortalWarnUnsaved = { v: false, set: function (n, on) { this.v = on === true; }, any: function () { return this.v; } }; return 1;");
        await b.type('Event name', 'Half written');
        await b.evaluate(`window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); return 1;`);
        await sleep(300);
        check('S5 an unsaved form asks "Discard this notice?" and the page-wide warning is on',
            [!!(await b.evaluate('return document.querySelector("[data-discard-dialog]") !== null;')), await b.evaluate('return window.PortalWarnUnsaved.any();')], [true, true]);
        await b.evaluate('var k = document.querySelector("[data-keep-editing]"); if (k) { k.click(); } return 1;');
        check('S5b "keep editing" leaves the typed words', await b.evaluate('return (document.querySelector(\'input[placeholder="Event name"]\') || {}).value;'), 'Half written');
        // Upload hint and drop.
        check('S6 the form says which files are accepted and how big', await b.evaluate('var h = document.querySelector("[data-upload-hint]"); return h ? h.textContent.indexOf("15 MB") > -1 : false;'), true);
        // Details are text, never markup; describe-the-picture is sent.
        await b.evaluate(`var input = document.querySelector('input[type=file]'); var dt = new DataTransfer(); dt.items.add(new File(['x'], 'a.png', { type: 'image/png' })); input.files = dt.files; input.dispatchEvent(new Event('change', { bubbles: true })); return 1;`);
        await b.waitFor('return !!document.querySelector("[data-alt-text]");', 'the picture description box');
        await sleep(600);
        await b.evaluate(`var d = document.querySelector('#nb-details'); Object.getOwnPropertyDescriptor(Object.getPrototypeOf(d), 'value').set.call(d, 'Bring <b>lunch</b>'); d.dispatchEvent(new Event('input', { bubbles: true }));
            var a = document.querySelector('[data-alt-text]'); Object.getOwnPropertyDescriptor(Object.getPrototypeOf(a), 'value').set.call(a, 'Children planting bulbs'); a.dispatchEvent(new Event('input', { bubbles: true })); return 1;`);
        fake.saves = [];
        await b.clickButton('Save as draft');
        await b.waitFor('return document.body.innerText.indexOf("Half written") > -1 && document.querySelector("[data-save-draft]") !== null || true;', 'the save');
        for (let i = 0; i < 50 && fake.saves.length === 0; i += 1) { await sleep(100); }
        const sentDraft = fake.saves[0]?.poster ?? {};
        check('S7 Save as draft sends draft, the picture description and the details exactly as typed',
            [sentDraft.draft, sentDraft.altText, sentDraft.details], [true, 'Children planting bulbs', 'Bring <b>lunch</b>']);
        reset([real({ id: 's6', title: 'With details', details: 'Bring <b>lunch</b>', altText: 'A description of it', image: '/x.png' })]);
        await b.open(`${base}/board`); await drawn('s6');
        check('S8 the card picture uses the described words', await b.evaluate(`var i = document.querySelector('[data-card-id="s6"] img'); return i ? i.alt : null;`), 'A description of it');
        await b.evaluate(`document.querySelector('[data-card-id="s6"]').click(); return 1;`);
        await b.waitFor('return !!document.querySelector("[data-notice-details]");', 'the details strip');
        check('S9 details show as text, not as a bold element', await b.evaluate(`var d = document.querySelector('[data-notice-details]'); return [d.textContent.trim(), d.querySelector('b') === null];`), ['Bring <b>lunch</b>', true]);
        check('S10 no PDF link when the notice has no next date', await b.evaluate('return document.querySelector("[data-pdf-link]") === null;'), true);
        // Videos on cards never autoplay.
        reset([real({ id: 's7', title: 'Clip', mediaType: 'video', image: '/v.mp4' })]);
        await b.open(`${base}/board`); await drawn('s7');
        check('S11 a video card shows a play mark and its <video> does not autoplay', await b.evaluate(`var v = document.querySelector('[data-card-id="s7"] video'); return [document.querySelector('[data-card-id="s7"] [data-play-mark]') !== null, v ? v.autoplay : null];`), [true, false]);

        // ── T. #1257 B3: hand-edits 38 to 43 ───────────────────────────────────────────────────
        console.log('T. Board script, part 2: add to calendar, undo, details strip, search, day chips, counts, put-back pictures');
        const open = async (id) => { await b.evaluate(`document.querySelector('[data-card-id="${id}"]').click(); return 1;`); await b.waitFor('return !!document.querySelector("[data-notice-strip]") || !!document.querySelector("[data-event-link]") || document.body.innerText.indexOf("TAP OUTSIDE TO CLOSE") > -1;', 'the notice to open'); };
        const dated = (over = {}) => real({ nextAt: '2099-03-01 19:00', whenLabel: 'Sunday 1 March, 19:00', image: '/x.png', mediaType: 'image', ...over });
        const settle = async (ms = 400) => { await sleep(ms); };
        // T1: a dated picture notice gets the portal's own calendar file, counted when pressed.
        reset([dated({ id: 'p31', title: 'Harvest picture', location: 'The hall' })]);
        await b.open(`${base}/board`); await drawn('p31'); await open('p31');
        const ics = await b.evaluate(`var a = document.querySelector('[data-ics-link]'); return a ? [a.getAttribute('href'), a.hasAttribute('download')] : null;`);
        check('T1 a dated notice offers the portal\'s own calendar file', ics, ['/noticeboard/ics?notice=31', true]);
        // T3: the strip tells when and where, as text, and a manager gets Edit and Remove.
        check('T3 the strip says when and where as plain text, and a manager has Edit and Remove',
            await b.evaluate(`var s = document.querySelector('[data-notice-strip]'); return s ? [s.querySelector('[data-strip-when]').textContent, s.querySelector('[data-strip-where]').textContent, !!s.querySelector('[data-strip-edit]'), !!s.querySelector('[data-strip-remove]')] : null;`),
            ['Sunday 1 March, 19:00', 'The hall', true, true]);
        // T8: opening and pressing the calendar link each count once, and the count says nothing about who.
        await b.evaluate(`var a = document.querySelector('[data-ics-link]'); a.addEventListener('click', function (e) { e.preventDefault(); }); a.click(); return 1;`);
        await settle(900);
        // The portal's own file counts itself where it is served (ics.php), so following that link sends NO beacon:
        // a beacon as well counted every download twice (hand-edit 44).
        check('T8 an opening was counted, and the download of the portal\'s own file sent no beacon (the server counts it); a count is only the board, the notice and the word',
            fake.counts.map((c) => [Object.keys(c).sort().join(','), c.poster, c.kind]), [['board,kind,poster', 'p31', 'open']]);
        // T2: with no file from the portal the board makes a plain one itself.
        reset([dated({ id: 'p32', title: 'No file from the portal' })]);
        await b.open(`${base}/board`); await drawn('p32');
        await b.evaluate('delete window.NoticeboardHost.icsUrl; return 1;');
        await open('p32');
        check('T2 with no calendar file from the portal, a button makes one in the browser', await b.evaluate('return [document.querySelector("[data-ics-link]") === null, document.querySelector("[data-ics-button]") !== null];'), [true, true]);
        // T2b: the file made in the browser never reaches the server, so ONLY that path sends the 'ics' beacon.
        fake.counts = [];
        await b.evaluate('document.querySelector("[data-ics-button]").click(); return 1;');
        await settle(900);
        check('T2b the browser-made calendar file is counted by the beacon, once', fake.counts.map((c) => c.kind), ['ics']);
        // T9: event page click is counted as a link.
        reset([dated({ id: 'p33', title: 'Has a link', link: 'https://events.example.test/x' })]);
        await b.open(`${base}/board`); await drawn('p33'); await open('p33');
        await b.evaluate(`var a = document.querySelector('[data-event-link]'); a.addEventListener('click', function (e) { e.preventDefault(); }); a.click(); return 1;`);
        await settle(900);
        check('T9 following the event page link is counted as a link', fake.counts.map((c) => c.kind), ['open', 'link']);
        // T4/T5: Remove, then Undo puts it back; a refused Undo says why and leaves it removed.
        reset([dated({ id: 'p34', title: 'Take me away' }), dated({ id: 'p35', title: 'Stay here' })]);
        await b.open(`${base}/board`); await drawn('p34'); await b.openAddDrawer();
        await b.clickButton('Remove');
        await b.waitFor('return !!document.querySelector("[data-undo-toast]");', 'the Undo offer');
        check('T4 after a removal the board says "Removed." and offers Undo', await b.evaluate('return document.querySelector("[data-undo-toast]").textContent.replace(/\\s+/g, " ").trim();'), 'Removed. Undo');
        await b.evaluate('document.querySelector("[data-undo-button]").click(); return 1;');
        await b.waitFor('return document.querySelector("[data-undo-toast]") === null && document.body.innerText.indexOf("Put back") > -1;', 'the notice to come back');
        const restoreSent = fake.saves.find((x) => x.restore !== undefined);
        check('T5 Undo asks the portal to put that notice back, naming the version the removal left', restoreSent === undefined ? null : [/^p3[45]$/.test(restoreSent.restore), restoreSent.revision], [true, 4]);
        // T5b: a refusal is said in the portal's own words
        reset([dated({ id: 'p36', title: 'Changed meanwhile' })]);
        fake.restore = '409';
        await b.open(`${base}/board`); await drawn('p36'); await b.openAddDrawer();
        await b.clickButton('Remove');
        await b.waitFor('return !!document.querySelector("[data-undo-toast]");', 'the Undo offer');
        await b.evaluate('document.querySelector("[data-undo-button]").click(); return 1;');
        await b.waitFor('return document.body.innerText.indexOf("was not put back") > -1;', 'the refusal');
        check('T5b a refused Undo says why', (await b.evaluate(TEXT)).includes('Someone else changed this notice since it was removed'), true);
        fake.restore = 'ok';
        // T6: search looks at title, sub-label and place.
        reset([real({ id: 'p41', title: 'Quiz night', kicker: 'Youth', location: 'Hall' }), real({ id: 'p42', title: 'Soup lunch', kicker: 'Kitchen team', location: 'Café' }), real({ id: 'p43', title: 'Jumble sale', kicker: 'Fundraising', location: 'Village green' })]);
        await b.open(`${base}/board`); await drawn('p41');
        const shown = async () => b.evaluate(`return Array.prototype.slice.call(document.querySelectorAll('[data-card-id]')).map(function (e) { return e.getAttribute('data-card-id'); }).sort().join(',');`);
        await b.type('Search notices', 'quiz'); await settle(300);
        const byTitle = await shown();
        await b.type('Search notices', 'kitchen'); await settle(300);
        const bySub = await shown();
        await b.type('Search notices', 'GREEN'); await settle(300);
        const byPlace = await shown();
        await b.type('Search notices', 'zzz'); await settle(300);
        const none = [await shown(), (await b.evaluate(TEXT)).includes('No notices match your search.')];
        check('T6 search matches title, sub-label and place, ignoring capitals, and says when nothing matches', [byTitle, bySub, byPlace, none], ['p41', 'p42', 'p43', ['', true]]);
        // T7: Today and This week use the day words the portal sent; badges say the same.
        reset([real({ id: 'p51', title: 'Right now', dayWord: 'today' }), real({ id: 'p52', title: 'Soon', dayWord: 'week' }), real({ id: 'p53', title: 'Later', dayWord: '' })]);
        await b.open(`${base}/board`); await drawn('p51');
        const badges = await b.evaluate(`return Array.prototype.slice.call(document.querySelectorAll('[data-day-badge]')).map(function (e) { return e.textContent.trim(); }).sort().join('|');`);
        await b.evaluate(`document.querySelector('[data-nb-when="today"]').click(); return 1;`); await settle(300);
        const todayOnly = await shown();
        await b.evaluate(`document.querySelector('[data-nb-when="week"]').click(); return 1;`); await settle(300);
        const thisWeek = await shown();
        check('T7 the day chips and badges follow the portal\'s own day words', [badges, todayOnly, thisWeek], ['THIS WEEK|TODAY', 'p51', 'p51,p52']);
        // T10: a notice whose own picture was cleared away says so instead of a broken picture.
        reset([real({ id: 'p61', title: 'Photo gone', image: '/gone.png', pictureGone: true })]);
        await b.open(`${base}/board`); await drawn('p61');
        check('T10 a notice whose picture is gone shows a note and no picture', await b.evaluate(`return [document.querySelector('[data-picture-gone-badge]') !== null, document.querySelector('[data-card-id="p61"] img') === null];`), [true, true]);
        // T11: the strip's Remove asks first and closes the opened notice.
        reset([dated({ id: 'p71', title: 'Strip remove' })]);
        await b.open(`${base}/board`); await drawn('p71'); await open('p71');
        b.acceptDialogs = true;
        await b.evaluate('setTimeout(function () { document.querySelector("[data-strip-remove]").click(); }, 0); return 1;');
        await b.waitFor('return !!document.querySelector("[data-undo-toast]");', 'the removal');
        check('T11 the strip\'s Remove asks first, removes the notice, closes it and offers Undo', [b.dialogs.length, await b.evaluate('return document.querySelector("[data-notice-strip]") === null;')], [1, true]);

        // ── U. #1257 B5: hand-edits 45 and 46 — keyboard, screen reader, the board's words ─────────────
        console.log('U. Keyboard and screen-reader access, and the board\'s words in Welsh');
        const act = 'var a = document.activeElement; return a ? (a.getAttribute("data-card-id") || a.getAttribute("data-nb-layer") || a.getAttribute("aria-label") || a.tagName) : null;';
        const insideLayer = (name) => `var l = document.querySelector('[data-nb-layer="${name}"]'); return !!l && l.contains(document.activeElement);`;
        reset([dated({ id: 'u1', title: 'First notice', category: 'Music' }), dated({ id: 'u2', title: 'Second notice', category: 'Music' }), dated({ id: 'u3', title: 'Third notice', category: 'Music' })]);
        await b.open(`${base}/board`); await drawn('u3'); await settle(500);
        check('U1 every card is a button with a name, and only ONE is a tab stop for the whole wall',
            await b.evaluate(`var c = Array.prototype.slice.call(document.querySelectorAll('[data-card-id]')); return [c.every(function (e) { return e.getAttribute('role') === 'button' && (e.textContent.trim() !== '' || !!e.querySelector('img[alt]:not([alt=""])')); }), c.filter(function (e) { return e.getAttribute('tabindex') === '0'; }).length];`), [true, 1]);
        check('U2 the board has a labelled region, and the controls say their state (day and category chips are toggle buttons)',
            await b.evaluate(`var r = document.querySelector('[role="region"][aria-label="Notices"]'); var chips = Array.prototype.slice.call(document.querySelectorAll('[data-nb-searchrow] ~ * [role="button"][aria-pressed], [role="button"][aria-pressed]')); return [!!r, chips.length > 0 && chips.every(function (e) { return e.getAttribute('aria-pressed') === 'true' || e.getAttribute('aria-pressed') === 'false'; })];`), [true, true]);
        // Arrow keys move between cards; Tab leaves the wall instead of walking every card.
        await b.evaluate(`document.querySelector('[data-card-id="u1"]').focus(); return 1;`);
        await b.key('ArrowRight'); const afterRight = await b.evaluate(act);
        await b.key('Home'); const afterHome = await b.evaluate(act);
        await b.key('End'); const afterEnd = await b.evaluate(act);
        await b.evaluate(`document.querySelector('[data-card-id="u1"]').focus(); return 1;`);
        await b.key('Tab'); const afterTab = await b.evaluate(act);
        check('U3 arrow keys, Home and End move between cards, and Tab goes on to the next control', [afterRight !== 'u1' && /^u\d$/.test(afterRight), afterHome, afterEnd, /^u\d$/.test(afterTab)], [true, 'u1', 'u3', false]);
        // Enter opens the notice, focus moves in, Tab and Shift+Tab stay inside, Escape closes and gives focus back.
        await b.evaluate(`document.querySelector('[data-card-id="u2"]').focus(); return 1;`);
        await b.key('Enter'); await b.waitFor('return !!document.querySelector(\'[data-nb-layer="detail"]\');', 'the opened notice'); await sleep(300);
        check('U4 Enter opens a notice as a modal dialog named by the notice, with focus moved into it',
            await b.evaluate(`var l = document.querySelector('[data-nb-layer="detail"]'); return [l.getAttribute('role'), l.getAttribute('aria-modal'), l.getAttribute('aria-label'), l.contains(document.activeElement), document.activeElement.getAttribute('aria-label')];`), ['dialog', 'true', 'Second notice', true, 'Close']);
        let stays = true;
        const where = `var l = document.querySelector('[data-nb-layer="detail"]'); var f = Array.prototype.filter.call(l.querySelectorAll('button:not([disabled]),a[href],input,select,textarea,[tabindex="0"]'), function (e) { return e.getClientRects().length > 0; }); return [f.length, f.indexOf(document.activeElement)];`;
        const forward = [];
        for (let i = 0; i < 14; i += 1) { await b.key('Tab'); if (await b.evaluate(insideLayer('detail')) !== true) { stays = false; } forward.push((await b.evaluate(where))[1]); }
        const total = (await b.evaluate(where))[0];
        // Going forward it must visit every control and then come round to the first again; going back it must come round to the last.
        const wrapsForward = forward.some((v, i) => i > 0 && v === 0 && forward[i - 1] === total - 1);
        const back = [];
        for (let i = 0; i < total + 3; i += 1) { await b.key('Tab', true); if (await b.evaluate(insideLayer('detail')) !== true) { stays = false; } back.push((await b.evaluate(where))[1]); }
        const wrapsBack = back.some((v, i) => i > 0 && v === total - 1 && back[i - 1] === 0);
        check('U5 Tab and Shift+Tab never leave the opened notice, and go round from the last control to the first and back (Escape still closes it)', [stays, total > 1, wrapsForward, wrapsBack], [true, true, true, true]);
        await b.key('Escape'); await b.waitFor('return !document.querySelector(\'[data-nb-layer="detail"]\');', 'the notice to close'); await sleep(300);
        check('U6 Escape closes the notice and focus goes back to the card that opened it', await b.evaluate(act), 'u2');
        // The close cross works from the keyboard.
        await b.key('Enter'); await b.waitFor('return !!document.querySelector(\'[data-nb-layer="detail"]\');', 'the notice again'); await sleep(300);
        await b.key('Enter'); await b.waitFor('return !document.querySelector(\'[data-nb-layer="detail"]\');', 'the notice to close from its cross'); await sleep(300);
        check('U7 the cross is a real, named button: Enter on it closes the notice and returns focus', await b.evaluate(act), 'u2');
        // Day chips toggle from the keyboard and say so.
        reset([dated({ id: 'u4', title: 'Right now', dayWord: 'today' }), dated({ id: 'u5', title: 'Later', dayWord: '' })]);
        await b.open(`${base}/board`); await drawn('u4'); await settle(400);
        await b.evaluate(`document.querySelector('[data-nb-when="today"]').focus(); return 1;`);
        await b.key('Enter'); await sleep(200);
        const pressedOn = await b.evaluate(`return [document.querySelector('[data-nb-when="today"]').getAttribute('aria-pressed'), document.querySelectorAll('[data-card-id]').length];`);
        await b.key(' '); await sleep(200);
        const pressedOff = await b.evaluate(`return [document.querySelector('[data-nb-when="today"]').getAttribute('aria-pressed'), document.querySelectorAll('[data-card-id]').length];`);
        check('U8 the Today chip is a toggle: Enter turns it on (aria-pressed true), Space turns it off', [pressedOn, pressedOff], [['true', 1], ['false', 2]]);
        // The number of notices is said after a search settles; a removal says "Removed. Undo".
        await b.type('Search notices', 'Right'); await sleep(900);
        const said = await b.evaluate(`var l = document.querySelector('[data-nb-live]'); return l ? [l.getAttribute('role'), l.getAttribute('aria-live'), l.textContent] : null;`);
        check('U9 a polite live region says how many notices a search leaves', said, ['status', 'polite', '1 notice']);
        // The editor: Escape on a changed form asks first; focus goes to the safe answer, Tab stays in the question, and back again.
        reset([dated({ id: 'u6', title: 'Edit me' })]);
        await b.open(`${base}/board`); await drawn('u6');
        await b.openAddDrawer(); await sleep(300);
        check('U10 the editor opens as a dialog with focus inside it', await b.evaluate(`var l = document.querySelector('[data-nb-layer="admin"]'); return [l.getAttribute('role'), l.getAttribute('aria-modal'), l.contains(document.activeElement)];`), ['dialog', 'true', true]);
        await b.type('Event name', 'Half typed');
        await b.evaluate(`document.querySelector('input[placeholder="Event name"]').focus(); return 1;`);
        await b.key('Escape'); await b.waitFor('return !!document.querySelector("[data-discard-dialog]");', 'the discard question'); await sleep(200);
        const dlg = await b.evaluate(`var d = document.querySelector('[data-discard-dialog]'); return [d.getAttribute('role'), d.getAttribute('aria-modal'), document.activeElement.hasAttribute('data-keep-editing')];`);
        let dlgStays = true;
        for (let i = 0; i < 5; i += 1) { await b.key('Tab'); if (await b.evaluate('var d = document.querySelector("[data-discard-dialog]"); return d.contains(document.activeElement);') !== true) { dlgStays = false; } }
        for (let i = 0; i < 3; i += 1) { await b.key('Tab', true); if (await b.evaluate('var d = document.querySelector("[data-discard-dialog]"); return d.contains(document.activeElement);') !== true) { dlgStays = false; } }
        check('U11 the discard question takes focus (on "Keep editing") and Tab stays inside it', [dlg, dlgStays], [['alertdialog', 'true', true], true]);
        await b.key('Escape'); await b.waitFor('return !document.querySelector("[data-discard-dialog]");', 'the question to close'); await sleep(200);
        check('U12 answering the question puts focus back inside the editor, with what was typed kept', await b.evaluate(`return [document.querySelector('[data-nb-layer="admin"]').contains(document.activeElement), document.querySelector('input[placeholder="Event name"]').value];`), [true, 'Half typed']);
        check('U13 the colour choices are named and say which is chosen', await b.evaluate(`var s = Array.prototype.slice.call(document.querySelectorAll('[data-nb-layer="admin"] [aria-label^="Colour: "]')); return [s.length, s.filter(function (e) { return e.getAttribute('aria-pressed') === 'true'; }).length, s[0] ? s[0].getAttribute('aria-label') : ''];`), [8, 1, 'Colour: Teal']);
        check('U14 the page is told to respect reduced motion (the board marks itself)', await b.evaluate(`return document.getElementById('noticeboard-root').classList.contains('nb-reduce');`), true);
        // Removal says so aloud.
        reset([dated({ id: 'u7', title: 'Strip remove two' })]);
        await b.open(`${base}/board`); await drawn('u7'); await open('u7');
        b.acceptDialogs = true;
        await b.evaluate('setTimeout(function () { document.querySelector("[data-strip-remove]").click(); }, 0); return 1;');
        await b.waitFor('return !!document.querySelector("[data-undo-toast]");', 'the removal'); await sleep(400);
        check('U15 a removal is said aloud with its Undo', await b.evaluate(`return document.querySelector('[data-nb-live]').textContent;`), 'Removed. Undo');
        // Words: Welsh where there is a translation, English where there is none, and never a notice's own words.
        pageWords = { '+ Add notice': '+ Ychwanegu hysbysiad', 'Search notices': 'Chwilio hysbysiadau', 'Event name': 'Enw’r digwyddiad', 'Cancel': 'Diddymu', 'Contact': 'Cysylltu', 'On the board ({n})': 'Ar y bwrdd ({n})', 'Colour: {x}': 'Lliw: {x}', 'Teal': 'Gwyrddlas', 'Close': 'Cau', '{n} notices': '{n} hysbysiad', '1 notice': '1 hysbysiad' };
        reset([dated({ id: 'w1', title: 'Cancel', kicker: 'Contact', category: 'Music', image: '', mediaType: '' })]);
        await b.open(`${base}/board`); await drawn('w1'); await settle(500);
        const welsh = await b.evaluate(`var t = document.getElementById('noticeboard-root').parentNode.innerText; var card = document.querySelector('[data-card-id="w1"]'); return [t.indexOf('+ Ychwanegu hysbysiad') > -1, document.querySelector('[data-nb-search]').getAttribute('placeholder'), document.querySelector('[data-nb-search]').getAttribute('aria-label'), card.textContent.indexOf('Cancel') > -1 && card.textContent.indexOf('Diddymu') < 0 && card.textContent.indexOf('Contact') > -1 && card.textContent.indexOf('Cysylltu') < 0];`);
        check('U16 the board speaks the words it was given, and leaves a notice\'s own words alone (a notice called "Cancel")', welsh, [true, 'Chwilio hysbysiadau', 'Chwilio hysbysiadau', true]);
        await b.clickButton('+ Ychwanegu hysbysiad'); await b.waitFor('return !!document.querySelector(\'input[placeholder="Enw’r digwyddiad"]\');', 'the Welsh editor'); await sleep(300);
        const cy2 = await b.evaluate(`var t = document.querySelector('[data-nb-layer="admin"]').textContent; var s = document.querySelector('[data-nb-layer="admin"] [aria-label^="Lliw: "]'); return [t.indexOf('Ar y bwrdd (1)') > -1, document.querySelector('[data-nb-layer="admin"] input[placeholder="Enw’r digwyddiad"]') !== null, s ? s.getAttribute('aria-label') : null, document.querySelector('[data-nb-layer="admin"] [aria-label="Cau"]') !== null, t.indexOf('Colour (text posters)') > -1];`);
        check('U17 words with a number, names given in the code, and a word with NO translation (it stays English)', cy2, [true, true, 'Lliw: Gwyrddlas', true, true]);
        // 🏷️ #1257 (fix B5): EVERY place the board prints somebody's own words leaves them alone, even when they equal a board word.
        pageWords = { 'Close': 'Cau', 'Cancel': 'Diddymu', 'All': 'Pob un', 'Notices': 'Hysbysiadau', 'Watch on {x}': 'Gwylio ar {x}', 'Colour: {x}': 'Lliw: {x}', '+ Add notice': '+ Ychwanegu hysbysiad', 'Event name': 'Enw’r digwyddiad' };
        pageTitle = 'Notices'; pageSubtitle = 'Close'; pageCategories = ['Cancel', 'Other'];
        reset([dated({ id: 'w2', title: 'Close', details: 'Cancel', location: 'All', kicker: 'Close', category: 'Cancel', image: '', mediaType: '' })]);
        await b.open(`${base}/board`); await drawn('w2'); await settle(500);
        const wall = await b.evaluate(`var root = document.getElementById('noticeboard-root'); var chips = Array.prototype.map.call(document.querySelectorAll('[role="button"][aria-pressed]'), function (e) { return e.textContent; }); return [root.innerText.indexOf('Notices') > -1 && root.innerText.indexOf('Hysbysiadau') < 0, root.innerText.toUpperCase().indexOf('CLOSE') > -1 && root.innerText.indexOf('Cau') < 0, chips.indexOf('Pob un') > -1 && chips.indexOf('Cancel') > -1 && chips.indexOf('Diddymu') < 0];`);
        check('U21 the board name, its sub-heading and a category chip are left alone; the "All" chip is translated', wall, [true, true, true]);
        await open('w2'); await settle(500);
        const dlgW = await b.evaluate(`var l = document.querySelector('[data-nb-layer="detail"]'); var det = document.querySelector('[data-notice-details]'); var where = document.querySelector('[data-strip-where]'); return [l.getAttribute('aria-label'), det ? det.textContent : null, where ? where.textContent : null, l.innerText.indexOf('Cau') < 0 && l.innerText.indexOf('Diddymu') < 0 && l.innerText.indexOf('Pob un') < 0];`);
        check('U22 an opened notice called "Close" with details "Cancel" and place "All": its name, details, place and caption stay English', dlgW, ['Close', 'Cancel', 'All', true]);
        await b.key('Escape'); await settle(400);
        await b.clickButton('+ Ychwanegu hysbysiad'); await b.waitFor('return !!document.querySelector(\'input[placeholder="Enw’r digwyddiad"]\');', 'the Welsh editor'); await sleep(300);
        await b.type('Enw’r digwyddiad', 'Close');
        await b.evaluate(`var ta = document.querySelector('[data-nb-layer="admin"] input[placeholder="Venue / address"]'); if (ta) { var set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set; set.call(ta, 'All'); ta.dispatchEvent(new Event('input', { bubbles: true })); } return 1;`); await sleep(300);
        const edW = await b.evaluate(`var a = document.querySelector('[data-nb-layer="admin"]'); var opts = Array.prototype.map.call(a.querySelectorAll('select[aria-label="Category"] option'), function (o) { return o.textContent; }); var prev = Array.prototype.some.call(a.querySelectorAll('[data-nb-user]'), function (e) { return e.textContent === 'Close'; }); return [opts.join('|'), prev, a.innerText.indexOf('Pob un') < 0];`);
        check('U23 the editor: category options and the preview (title "Close", place "All") stay English', edW, ['Cancel|Other', true, true]);
        pageWords = null; pageTitle = ''; pageSubtitle = ''; pageCategories = null;
        // axe over the board in three states (colour contrast is not judged here: axe cannot see through a picture or a blur, and the board's colours are a manager's choice).
        reset([dated({ id: 'x1', title: 'Axe one', category: 'Music' }), dated({ id: 'x2', title: 'Axe two', category: 'Music', image: '', mediaType: '' })]);
        await b.open(`${base}/board`); await drawn('x2'); await settle(500);
        check('U18 axe: no serious or critical finding on the wall', await b.axe(), []);
        await open('x1'); await settle(400);
        check('U19 axe: none on an opened notice', await b.axe(), []);
        await b.key('Escape'); await settle(400);
        await b.openAddDrawer(); await settle(400);
        check('U20 axe: none on the editor', await b.axe(), []);
    } finally {
        await stop();
    }
    console.log('');
    console.log(`${passed + failed} checks: ${passed} passed, ${failed} failed.`);
    process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => { console.error(`REFUSED: ${error.message}`); process.exit(2); });
