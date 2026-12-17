/**
 * A field that only applies for one choice is shown only for that choice.
 *
 * Path: tools/conditional-fields-selftest.mjs
 *
 * WHY THIS EXISTS
 * ---------------
 * The event form showed "Reason for cancelling or postponing" while the status
 * was Published. `data-portal-show-when`, read by
 * web/public_html/assets/js/portal-actions.js, hides such a field. That happens
 * only in the browser, so this loads the real script file in a real headless
 * browser over a small fixture page, and checks: the first drawing, switching
 * live, that typed text survives and is still sent, two conditions at once, a
 * tick box, radio buttons, `required`, a box refused while hidden, and the
 * "stay while it holds text" option. It also checks that the real pages carry
 * the attributes, as text.
 *
 * WHAT IT CANNOT DO: it does not sign in to a portal or draw the real pages,
 * so it says nothing about their layout or about what each handler stores.
 *
 * Needs node with a global WebSocket and Chrome, Chromium or Edge; refuses
 * (exit 2) without them. The browser plumbing is that of
 * tools/csrf-carriers-selftest.mjs.
 *
 * HOW TO RUN IT
 *   node tools/conditional-fields-selftest.mjs
 *
 * Package: WebMS-Intra / self-tests
 * Copyright: All Rights Reserved -- MWBM Partners Ltd
 */

import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { mkdtemp, writeFile, copyFile, rm } from 'node:fs/promises';
import { existsSync } from 'node:fs';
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
const ASSETS = path.join(ROOT, 'web', 'public_html', 'assets', 'js');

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

const option = (value, selected = false) => `<option${selected ? ' selected' : ''}>${value}</option>`;
const PAGE = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>fixture</title></head><body>
<form id="ev"><select name="status">${['draft', 'published', 'cancelled', 'postponed'].map((v) => option(v, v === 'published')).join('')}</select>
  <div id="reason" data-portal-show-when="status=cancelled,postponed"><textarea name="cancelReason"></textarea></div></form>
<form id="redrawn"><select name="status">${option('draft')}${option('cancelled', true)}</select>
  <div id="reason2" data-portal-show-when="status=cancelled,postponed"><textarea name="cancelReason">typed before</textarea></div></form>
<form id="rep"><select name="freq">${['weekly', 'monthly'].map((v) => option(v)).join('')}</select>
  <div id="mode" data-portal-show-when="freq=monthly"><select name="mode">${['day', 'weekday'].map((v) => option(v)).join('')}</select></div>
  <div id="week" data-portal-show-when="freq=monthly; mode=weekday"><input name="week"></div></form>
<form id="task"><input type="checkbox" name="on" value="1">
  <div id="every" data-portal-show-when="on=1"><input type="number" name="every" min="1" value="1" required></div></form>
<form id="qr"><input type="radio" name="p" value="local" checked><input type="radio" name="p" value="remote">
  <div id="creds" data-portal-show-when="p=remote"><input name="endpoint"></div></form>
<form id="bulk"><select name="s">${['none', 'cancelled'].map((v) => option(v)).join('')}</select>
  <div id="keep" data-portal-show-when="s=cancelled" data-portal-show-when-filled><textarea name="why"></textarea></div></form>
<script src="/portal-actions.js" defer></script>
</body></html>`;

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
                '&& document.getElementById("reason") !== null) ? 1 : 0;'
            ).catch(() => 0);
            if (ready === 1) { return; }
            await new Promise((r) => setTimeout(r, 100));
        }
        throw new Error(`${url}: the fixture never finished loading`);
    }
}

async function main() {
    /* ⚠️ SAY WHICH THING IS MISSING, rather than dying with a bare
          `WebSocket is not defined`. This needs a node with a global
          `WebSocket` — measured only on the v26.11.1 this was written on, so
          no version number is claimed here; older node has it behind a flag or
          not at all. The workflow pins a version with `actions/setup-node` for
          the same reason. */
    if (typeof WebSocket === 'undefined') {
        console.error('REFUSED: this node has no global WebSocket, so the browser');
        console.error(`cannot be driven. node here is ${process.version}.`);
        console.error('Use a node that provides a global WebSocket (no package needed).');
        process.exit(2);
    }

    const browserPath = BROWSERS.find((p) => existsSync(p) === true);
    if (browserPath === undefined) {
        console.error('REFUSED: no Chromium-family browser found. Looked at:');
        for (const p of BROWSERS) { console.error(`  ${p}`); }
        console.error('');
        console.error('Set CHROME_PATH to one, or install Chrome, Chromium or Edge.');
        console.error('This test drives a REAL browser; it cannot be faked. It REFUSES');
        console.error('rather than skipping.');
        process.exit(2);
    }
    console.log(`Browser: ${browserPath}`);

    const work = await mkdtemp(path.join(tmpdir(), 'conditional-fields-'));
    const docroot = path.join(work, 'docroot');
    const profile = path.join(work, 'profile');
    await import('node:fs/promises').then((fs) => fs.mkdir(docroot, { recursive: true }));
    await copyFile(path.join(ASSETS, 'portal-actions.js'), path.join(docroot, 'portal-actions.js'));
    await writeFile(path.join(docroot, 'index.html'), PAGE, 'utf8');

    /* 🌐 NODE SERVES THE FIXTURE, NOT `php -S`.
          The first version shelled out to PHP. That works on this machine and
          would have made the test refuse on any runner without a PHP binary —
          for a test that needs no PHP at all, since every file it serves is
          static. One fewer thing that can be missing is one fewer reason for a
          guard to quietly not run (#646).

          Port 0 lets the operating system choose a free one. A fixed or random
          port can collide with something already listening, and a collision
          would look exactly like the browser failing to connect. */
    const types = { '.js': 'text/javascript', '.html': 'text/html; charset=utf-8' };
    const server = createServer(async (request, answer) => {
        const name = path.basename(new URL(request.url, 'http://x').pathname);
        try {
            const body = await readFile(path.join(docroot, name));
            answer.writeHead(200, { 'Content-Type': types[path.extname(name)] ?? 'text/plain' });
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
    ], { stdio: ['ignore', 'ignore', 'pipe'] });    // The browser prints its own debugging address when it is ready. Reading it
    // from there means nothing read out of a file decides where this connects.
    // The listener also keeps the pipe drained, so the browser cannot block on it.
    let said = '';
    edge.stderr.on('data', (chunk) => { if (said.length < 200000) { said += chunk; } });


    /* ⚠️ WAIT FOR EDGE TO ACTUALLY EXIT BEFORE REMOVING ITS PROFILE.
          Killing it and deleting immediately raced its cache writer and threw
          ENOTEMPTY on `Cache_Data` — AFTER every check had passed, so the run
          reported REFUSED over a successful test. Leftovers here are the
          machine's problem (the repository's own rule about not leaving
          throwaway state behind), so the removal is retried rather than
          skipped, and a failure to tidy is SAID rather than thrown. */
    const stop = async () => {
        const ended = new Promise((resolve) => {
            edge.once('exit', resolve);
            setTimeout(resolve, 5000);
        });
        try { edge.kill('SIGTERM'); } catch { /* already gone */ }
        await ended;
        try { server.close(); } catch { /* already closed */ }
        for (let i = 0; i < 20; i += 1) {
            try {
                await rm(work, { recursive: true, force: true });
                return;
            } catch {
                await new Promise((r) => setTimeout(r, 250));
            }
        }
        console.log(`NOTE: could not remove ${work} — please delete it by hand.`);
    };

    let browser = null;
    try {
        /* ⚠️ READ THE ADDRESS THE BROWSER CHOSE, never assume one.
              `--remote-debugging-port=0` makes it pick a free port and print
              the WebSocket address, port included, on its standard error as
              "DevTools listening on ws://...". Naming a port instead risks
              colliding with whatever is already listening on this machine, and
              a collision looks identical to the browser failing to start. */
        let wsUrl = null;
        for (let i = 0; i < 200 && wsUrl === null; i += 1) {
            const found = /DevTools listening on (ws:\/\/127\.0\.0\.1:\d+\/\S+)\s/.exec(said);
            if (found !== null) { wsUrl = found[1]; } else { await new Promise((r) => setTimeout(r, 100)); }
        }
        if (wsUrl === null) {
            throw new Error(
                `the browser never opened its debugging port (it printed no ` +
                `"DevTools listening on" line within 20s). Browser: ${browserPath}`
            );
        }

        const socket = new WebSocket(wsUrl);
        await new Promise((resolve, reject) => {
            socket.addEventListener('open', resolve);
            socket.addEventListener('error', () => reject(new Error('could not attach to Edge')));
        });
        browser = new Browser(socket);

        const target = await browser.send('Target.createTarget', { url: 'about:blank' }, false);
        const attached = await browser.send('Target.attachToTarget',
            { targetId: target.targetId, flatten: true }, false);
        browser.session = attached.sessionId;
        await browser.send('Page.enable');
        await browser.send('Runtime.enable');

        const base = `http://127.0.0.1:${port}`;
        const hidden = (id) => browser.evaluate(`return document.getElementById("${id}").hidden;`);
        const run = (js) => browser.evaluate(js + ' return true;');
        const choose = (form, name, value) => run(
            `var c = document.getElementById("${form}").elements["${name}"]; c.value = "${value}";`
            + ' c.dispatchEvent(new Event("change", { bubbles: true }));');

        console.log('A. The first drawing');
        await browser.goto(`${base}/index.html`);
        check('A1 hidden while the status is Published', await hidden('reason'), true);
        check('A2 shown when the page is drawn again with Cancelled chosen', await hidden('reason2'), false);

        console.log('B. Switching live');
        for (const [value, want] of [['cancelled', false], ['draft', true], ['postponed', false], ['published', true]]) {
            await choose('ev', 'status', value);
            check(`B ${value}: ${want ? 'hidden' : 'shown'}`, await hidden('reason'), want);
        }
        check('B5 the other form was not touched', await hidden('reason2'), false);

        console.log('C. What is sent does not change');
        await choose('ev', 'status', 'cancelled');
        await run('document.querySelector("#reason textarea").value = "Hall flooded";');
        await choose('ev', 'status', 'published');
        check('C1 typed text is still sent while the box is hidden',
            await browser.evaluate('return new FormData(document.getElementById("ev")).get("cancelReason");'), 'Hall flooded');
        check('C2 the box is not disabled',
            await browser.evaluate('return document.querySelector("#reason textarea").disabled;'), false);
        await choose('ev', 'status', 'cancelled');
        check('C3 and is there again on switching back',
            await browser.evaluate('return document.querySelector("#reason textarea").value;'), 'Hall flooded');

        console.log('D. Two conditions');
        check('D1 weekly: day-of-month choice hidden', await hidden('mode'), true);
        await choose('rep', 'freq', 'monthly');
        check('D2 monthly: day-of-month choice shown', await hidden('mode'), false);
        check('D3 monthly, same date: which-week hidden', await hidden('week'), true);
        await choose('rep', 'mode', 'weekday');
        check('D4 monthly, same weekday: which-week shown', await hidden('week'), false);
        await choose('rep', 'freq', 'weekly');
        check('D5 weekly again: which-week hidden', await hidden('week'), true);

        console.log('E. A tick box, and required');
        check('E1 unticked: hidden', await hidden('every'), true);
        check('E2 required is lifted while hidden',
            await browser.evaluate('var i = document.querySelector("#every input"); i.value = ""; return [i.required, document.getElementById("task").checkValidity()];'), [false, true]);
        await run('document.getElementById("task").elements.on.click();');
        check('E3 ticked: shown', await hidden('every'), false);
        check('E4 required is back',
            await browser.evaluate('return document.querySelector("#every input").required;'), true);
        await run('document.getElementById("task").elements.on.click();');
        check('E5 a box refused while hidden brings its wrapper back',
            await browser.evaluate('var i = document.querySelector("#every input"); i.value = "0"; var ok = document.getElementById("task").checkValidity(); return [ok, document.getElementById("every").hidden];'), [false, false]);

        console.log('F. Radio buttons');
        check('F1 first choice: hidden', await hidden('creds'), true);
        await run('document.querySelector(\'#qr input[value="remote"]\').click();');
        check('F2 second choice: shown', await hidden('creds'), false);

        console.log('G. Stay while it holds text');
        check('G1 empty, other choice: hidden', await hidden('keep'), true);
        await choose('bulk', 's', 'cancelled');
        await run('document.querySelector("#keep textarea").value = "words";');
        await choose('bulk', 's', 'none');
        check('G2 holding text: still shown', await hidden('keep'), false);
        await run('document.querySelector("#keep textarea").value = "";');
        await choose('bulk', 's', 'none');
        check('G3 emptied: hidden', await hidden('keep'), true);

        console.log('H. The real pages ask for it');
        const apps = (p) => readFile(path.join(ROOT, 'web', '_apps', p), 'utf8');
        for (const [file, needle] of [
            ['calendar/manage/_event_form.php', 'data-portal-show-when="status=cancelled,postponed"'],
            ['calendar/manage/_event_form.php', 'data-portal-show-when="repeatFrequency=monthly,quarterly,yearly; repeatMonthlyMode=weekday"'],
            ['calendar/manage/series-edit.php', 'data-portal-show-when="bulkStatus=cancelled,postponed" data-portal-show-when-filled'],
            ['calendar/manage/series-repattern.php', 'data-portal-show-when="repeatFrequency=monthly,quarterly,yearly; repeatMonthlyMode=weekday"'],
            ['calendar/event-hub.php', 'data-portal-show-when="resourceType=link"'],
            ['calendar/event-hub.php', 'data-portal-show-when="resourceType=note"'],
            ['admin/livestream/index.php', 'data-portal-show-when="platform=custom" data-portal-show-when-filled'],
            ['admin/settings/qr/index.php', 'data-portal-show-when="provider=cuercode"'],
            ['venues/generate.php', 'data-portal-show-when="groupType=recurring; frequency=custom"'],
            ['tasks/index.php', 'data-portal-show-when="isRecurring=1"'],
        ]) {
            check(`H ${file}: ${needle}`, (await apps(file)).includes(needle), true);
        }

        check('I not one uncaught exception or console error in the whole run',
            browser.errors.filter((e) => !e.includes('favicon')), []);
    } finally {
        await stop();
    }

    console.log('');
    console.log(`${passed + failed} checks: ${passed} passed, ${failed} failed.`);
    process.exit(failed === 0 ? 0 : 1);
}

main().catch(async (error) => {
    console.error(`REFUSED: ${error.message}`);
    process.exit(2);
});
