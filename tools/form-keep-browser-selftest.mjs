/**
 * Saved drafts and the "unsaved changes" warning, driven in a REAL browser.
 *
 * Path: tools/form-keep-browser-selftest.mjs
 *
 * WHY A BROWSER (D-065: where the property is "this code RUNS", drive it).
 * The draft is encrypted, stored, restored and erased by JavaScript in
 * `web/public_html/assets/js/portal-form-keep.js`; the page source is correct
 * whatever that script does, so no HTTP test can see a fault in it. Same
 * technique and the same reasoning as `tools/csrf-carriers-selftest.mjs`
 * (node's own WebSocket drives Chrome over the DevTools protocol; nothing to
 * install). It REFUSES rather than skipping when no browser is found.
 *
 * WHAT IT PROVES (#1263 M27 and A20; D-273, D-277)
 *   A. A draft is written ENCRYPTED: the stored text holds none of the typed
 *      words, and no password, hidden, form-token or anti-robot box is kept.
 *   B. The same session key restores the draft, with a "Restored ..." line
 *      (role="status") and a working Discard.
 *   C. Another session's key (the next sign-in) cannot read it, and ERASES it.
 *   D. A page whose key is empty (visitor, kiosk, signed out) writes no draft
 *      and ERASES every draft the browser holds.
 *   E. The sign-out button erases every draft before leaving the page.
 *   F. Sending the form erases its draft.
 *   G. A page with NO key tag at all neither writes nor erases (pages that draw
 *      their own head must not wipe a member's drafts).
 *   H. A draft altered on disk, or older than seven days, is erased not restored.
 *   I. The warning: silent when nothing changed, silent when a change is undone, 
 *      raised after a change, silent once the form is being sent. A scripted screen
 *      (the noticeboard) raises the same warning through window.PortalWarnUnsaved (#1257).
 *
 * WHAT IT CANNOT SHOW: that header.php prints the key only for a signed-in,
 * non-kiosk session (tools/form-keep-selftest.php drives that over HTTP); that
 * the real pages carry the attributes (same test); or protection from a script
 * running inside the page, which can read the key (stated in the script's header).
 */
import { spawn } from 'node:child_process';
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
// FORM_KEEP_SCRIPT lets a planted-fault run point at a changed copy; never set in normal use.
const SCRIPT = process.env.FORM_KEEP_SCRIPT ?? path.join(ROOT, 'web', 'public_html', 'assets', 'js', 'portal-form-keep.js');

const K1 = randomBytes(32).toString('base64');
const K2 = randomBytes(32).toString('base64');
const WORDS = 'my-private-prayer-words-9f3';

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

/* The fixture. ?key=<base64> prints the key tag with that value (empty prints an
   EMPTY tag, "none" prints no tag at all). The form has every kind of box the
   script must treat differently. */
// Values taken from the address are written into attributes, so they are escaped the way the portal's own pages do.
function esc(v) { return String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
function page(key, extra = '', name = 'prayer-1') {
    const meta = key === 'none' ? '' : `<meta name="portal-draft-key" content="${esc(key)}">`;
    return `<!doctype html><html lang="en"><head><meta charset="utf-8">${meta}<title>f</title></head><body>
<form id="f" method="post" action="/ok" data-portal-draft="${esc(name)}" data-portal-warn-unsaved>
 <input type="hidden" name="csrf_token" value="TOKEN"><input type="hidden" name="eventID" value="7">
 <input type="text" name="subject" value=""><textarea name="body"></textarea>
 <input type="password" name="pw" value=""><input type="text" name="captchaAnswer" value="">
 <input type="radio" name="visibility" value="leadership" checked><input type="radio" name="visibility" value="congregation">
 <input type="checkbox" name="isAnonymous" value="1">
 <button type="submit" id="send">Send</button>
</form>
<form id="out" method="post" action="/logout"><button type="submit" id="so" data-sign-out>Sign out</button></form>
${extra}
<script src="/portal-form-keep.js"></script></body></html>`;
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

/* Type into the form the way a person does: set the value, fire `input`. */
const TYPE = `
    function put(n, v){ var e = document.querySelector('[name="'+n+'"]'); e.value = v; e.dispatchEvent(new Event('input', {bubbles:true})); }
    put('subject', 'S-${WORDS}'); put('body', 'B-${WORDS}'); put('pw', 'hunter2'); put('captchaAnswer', 'xk4');
    var r = document.querySelector('[name="visibility"][value="congregation"]'); r.checked = true; r.dispatchEvent(new Event('change', {bubbles:true}));
    var c = document.querySelector('[name="isAnonymous"]'); c.checked = true; c.dispatchEvent(new Event('change', {bubbles:true}));
`;
const READ = `return { subject: document.querySelector('[name=subject]').value, body: document.querySelector('[name=body]').value,
  pw: document.querySelector('[name=pw]').value, cap: document.querySelector('[name=captchaAnswer]').value,
  token: document.querySelector('[name=csrf_token]').value, event: document.querySelector('[name=eventID]').value,
  vis: document.querySelector('[name=visibility]:checked').value, anon: document.querySelector('[name=isAnonymous]').checked,
  notice: document.querySelectorAll('[data-portal-draft-notice][role=status]').length };`;
const STORED = 'return Object.keys(localStorage).filter(function(k){return k.indexOf("portal-draft:")===0;});';

async function main() {
    if (typeof WebSocket === 'undefined') { console.error(`REFUSED: this node (${process.version}) has no global WebSocket.`); process.exit(2); }
    const browserPath = BROWSERS.find((p) => existsSync(p));
    if (browserPath === undefined) { console.error('REFUSED: no Chromium-family browser found. Set CHROME_PATH.'); process.exit(2); }
    console.log(`Browser: ${browserPath}`);

    const work = await mkdtemp(path.join(tmpdir(), 'form-keep-'));
    const script = await readFile(SCRIPT);
    const server = createServer((req, res) => {
        const u = new URL(req.url, 'http://x');
        if (u.pathname === '/portal-form-keep.js') { res.writeHead(200, { 'Content-Type': 'text/javascript' }); res.end(script); return; }
        if (u.pathname === '/p') { res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }); res.end(page(u.searchParams.get('key') ?? 'none', '', u.searchParams.get('name') ?? 'prayer-1')); return; }
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }); res.end('<!doctype html><title>after</title><p>after</p>');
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
        const P = (key) => `${base}/p?key=${encodeURIComponent(key)}`;

        console.log('A. A draft is written encrypted, and only the right boxes');
        await b.goto(P(K1));
        check('A0 secure page: WebCrypto is available (the premise of every check below)', await b.evaluate('return !!(window.crypto && crypto.subtle);'), true);
        await b.evaluate(TYPE); await sleep(1200);
        check('A1 one draft is stored', await b.evaluate(STORED), ['portal-draft:prayer-1']);
        const raw = await b.evaluate('return localStorage.getItem("portal-draft:prayer-1");');
        check('A2 the stored text holds none of the typed words', raw.includes(WORDS), false);
        check('A3 nor the password or anti-robot answer', raw.includes('hunter2') || raw.includes('xk4'), false);

        console.log('B. The same session key restores it');
        await b.goto(P(K1));
        const back = await b.evaluate(READ);
        check('B1 the typed boxes come back', [back.subject, back.body, back.vis, back.anon], [`S-${WORDS}`, `B-${WORDS}`, 'congregation', true]);
        check('B2 the password and anti-robot boxes were NOT kept', [back.pw, back.cap], ['', '']);
        check('B3 the hidden form token and id are the page\'s own', [back.token, back.event], ['TOKEN', '7']);
        check('B4 a "Restored" line with role=status is shown', back.notice, 1);
        await b.evaluate('document.querySelector("[data-portal-draft-notice] button").click();');
        const disc = await b.evaluate(READ);
        check('B5 Discard puts the form back as drawn and removes the line', [disc.subject, disc.body, disc.vis, disc.anon, disc.notice], ['', '', 'leadership', false, 0]);
        check('B6 and erases the draft', await b.evaluate(STORED), []);

        console.log('C. Another session\'s key cannot read it, and erases it');
        await b.goto(P(K1)); await b.evaluate(TYPE); await sleep(1200);
        check('C0 a draft exists again', await b.evaluate(STORED), ['portal-draft:prayer-1']);
        await b.goto(P(K2));
        const other = await b.evaluate(READ);
        check('C1 nothing restored under the new key', [other.subject, other.body, other.notice], ['', '', 0]);
        check('C2 and the old draft is gone', await b.evaluate(STORED), []);

        // A draft for a form that is NOT on the page being opened can only be found by the sweep.
        await b.goto(P(K1)); await b.evaluate(TYPE); await sleep(1200);
        await b.evaluate('localStorage.setItem("portal-draft:elsewhere", localStorage.getItem("portal-draft:prayer-1")); localStorage.removeItem("portal-draft:prayer-1");');
        await b.goto(P(K2));
        check('C3 another session\'s draft for a form not on this page is erased by the sweep', await b.evaluate(STORED), []);

        console.log('D. An EMPTY key (visitor, kiosk, signed out) writes nothing and erases everything');
        await b.goto(P(K1)); await b.evaluate(TYPE); await sleep(1200);
        await b.goto(P(''));
        check('D1 every draft erased on a page with an empty key', await b.evaluate(STORED), []);
        await b.evaluate(TYPE); await sleep(1200);
        check('D2 typing there writes no draft', await b.evaluate(STORED), []);

        console.log('E. The sign-out button erases every draft before leaving');
        await b.goto(P(K1)); await b.evaluate(TYPE); await sleep(1200);
        check('E0 a draft exists', await b.evaluate(STORED), ['portal-draft:prayer-1']);
        await b.evaluate('document.getElementById("so").click();'); await sleep(1000);
        check('E1 gone after pressing sign out', await b.evaluate(STORED), []);

        console.log('F. Sending the form erases its draft');
        await b.goto(P(K1)); await b.evaluate(TYPE); await sleep(1200);
        await b.evaluate('document.getElementById("send").click();'); await sleep(1000);
        check('F1 gone after sending', await b.evaluate(STORED), []);

        console.log('G. A page with no key tag at all neither writes nor erases');
        await b.goto(P(K1)); await b.evaluate(TYPE); await sleep(1200);
        await b.goto(P('none'));
        check('G1 the draft is still there', await b.evaluate(STORED), ['portal-draft:prayer-1']);
        await b.evaluate('localStorage.removeItem("portal-draft:prayer-1");'); await b.evaluate(TYPE); await sleep(1200);
        check('G2 typing there writes no draft', await b.evaluate(STORED), []);

        console.log('H. A tampered or old draft is erased, not restored');
        await b.goto(P(K1)); await b.evaluate(TYPE); await sleep(1200);
        await b.evaluate('var d = JSON.parse(localStorage.getItem("portal-draft:prayer-1")); d.ct = d.ct.slice(0, -6) + "AAAAAA"; localStorage.setItem("portal-draft:prayer-1", JSON.stringify(d));');
        await b.goto(P(K1));
        const tam = await b.evaluate(READ);
        check('H1 a changed draft restores nothing', [tam.subject, tam.notice], ['', 0]);
        check('H2 and is erased', await b.evaluate(STORED), []);
        await b.evaluate(TYPE); await sleep(1200);
        await b.evaluate('var d = JSON.parse(localStorage.getItem("portal-draft:prayer-1")); d.t = Date.now() - 8*24*3600*1000; localStorage.setItem("portal-draft:prayer-1", JSON.stringify(d));');
        await b.goto(P(K1));
        const old = await b.evaluate(READ);
        check('H3 an eight-day-old draft restores nothing', [old.subject, old.notice], ['', 0]);
        check('H4 and is erased', await b.evaluate(STORED), []);

        console.log('J. A draft made in one organisation is never restored into another\'s form (same session, same key)');
        const PB = (key) => `${base}/p?key=${encodeURIComponent(key)}&name=prayer-2`;
        await b.goto(P(K1)); await b.evaluate(TYPE); await sleep(1200);
        await b.goto(PB(K1));
        const orgB = await b.evaluate(READ);
        check('J1 organisation B\'s form (a different name) restores nothing', [orgB.subject, orgB.body, orgB.notice], ['', '', 0]);
        check('J2 organisation A\'s draft is left alone (not wrongly erased on switching)', await b.evaluate(STORED), ['portal-draft:prayer-1']);
        // Belt and braces: even filed under B's storage name, A's draft carries A's name and is refused.
        await b.evaluate('localStorage.setItem("portal-draft:prayer-2", localStorage.getItem("portal-draft:prayer-1"));');
        await b.goto(PB(K1));
        const forged = await b.evaluate(READ);
        check('J3 a draft whose stored name is not the form\'s own name is not restored', [forged.subject, forged.body, forged.notice], ['', '', 0]);
        await b.evaluate('localStorage.removeItem("portal-draft:prayer-1"); localStorage.removeItem("portal-draft:prayer-2");');

        console.log('I. The unsaved-changes warning');
        await b.goto(P('none'));
        const warn = 'var e = new Event("beforeunload", {cancelable:true}); window.dispatchEvent(e); return e.defaultPrevented;';
        check('I1 silent when nothing changed', await b.evaluate(warn), false);
        await b.evaluate('var s = document.querySelector("[name=subject]"); s.value = "x"; s.dispatchEvent(new Event("input", {bubbles:true}));');
        check('I2 raised after a change', await b.evaluate(warn), true);
        await b.evaluate('var s = document.querySelector("[name=subject]"); s.value = ""; s.dispatchEvent(new Event("input", {bubbles:true}));');
        check('I3 silent again when the change is undone', await b.evaluate(warn), false);
        await b.evaluate('var s = document.querySelector("[name=subject]"); s.value = "y"; document.getElementById("f").addEventListener("submit", function(e){ e.preventDefault(); }, true);' +
            'document.getElementById("f").dispatchEvent(new Event("submit", {cancelable:true}));');
        check('I4 silent once the form is being sent', await b.evaluate(warn), false);

        // #1257 B2: a scripted screen (the noticeboard) raises the same warning through window.PortalWarnUnsaved.
        await b.goto(P('none'));
        check('I5 the scripted-warning hook exists and starts quiet', await b.evaluate('return [typeof window.PortalWarnUnsaved, window.PortalWarnUnsaved.any()];'), ['object', false]);
        check('I5b silent before a screen says it has unsaved work', await b.evaluate(warn), false);
        await b.evaluate('window.PortalWarnUnsaved.set("noticeboard", true);');
        check('I5c raised while a scripted screen holds unsaved work', [await b.evaluate(warn), await b.evaluate('return window.PortalWarnUnsaved.any();')], [true, true]);
        await b.evaluate('window.PortalWarnUnsaved.set("noticeboard", false);');
        check('I5d silent again once that screen says it is clean', await b.evaluate(warn), false);

        check('Z not one uncaught exception or console error in the whole run', b.errors, []);
    } finally {
        await stop();
    }
    console.log(`\n${passed + failed} checks: ${passed} passed, ${failed} failed.`);
    process.exit(failed === 0 ? 0 : 1);
}
main().catch((e) => { console.error(`REFUSED: ${e.message}`); process.exit(2); });
