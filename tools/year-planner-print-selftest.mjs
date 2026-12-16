#!/usr/bin/env node
/**
 * Path: tools/year-planner-print-selftest.mjs
 * -----------------------------------------------------------------------------
 * The year planner, printed by a real browser.
 *
 * `/calendar/year-planner?format=print` is the planner as a page to print, and
 * what a member gets when the PDF tool is not installed. Its markup is the
 * same as the PDF's, but a browser lays it out with its own engine, so "it
 * fits in dompdf" says nothing about whether it fits here. This builds the
 * markup with the real class, opens it in a headless browser, prints it at the
 * page size its own `@page` rule asks for, and counts the pages: one sheet
 * must be one page, on every paper offered.
 *
 * It cannot see a browser whose print window has been set to a different
 * paper, or whether the result looks good.
 *
 * Needs PHP and a Chromium-family browser (CHROME_PATH, or Edge, Chrome or
 * Chromium in the usual places). Nothing is installed or downloaded.
 *
 * Usage: node tools/year-planner-print-selftest.mjs
 * -----------------------------------------------------------------------------
 */

import { spawn, execFileSync } from 'node:child_process';
import { mkdtemp, writeFile, readFile, rm } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath, pathToFileURL } from 'node:url';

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

let passed = 0;
let failed = 0;
function check(name, ok, detail = '') {
    if (ok === true) {
        passed += 1;
        console.log(`  ✓ ${name}`);
    } else {
        failed += 1;
        console.log(`  ✗ ${name}${detail === '' ? '' : `\n      ${detail}`}`);
    }
}

/* The markup, from the real class: a year with two events every Sunday. */
const PHP = `
require $argv[1] . '/web/_core/I18n.php';
require $argv[1] . '/web/_core/YearPlanner.php';
use Portal\\Core\\YearPlanner;
$events = [];
$day = new DateTimeImmutable('2027-01-03', new DateTimeZone('UTC'));
while ($day->format('Y') === '2027') {
    foreach (['10:30' => 'Morning Worship and Sabbath School', '18:00' => 'Evening fellowship'] as $time => $name) {
        $events[] = ['eventName' => $name, 'startDateTime' => $day->format('Y-m-d') . ' ' . $time . ':00', 'endDateTime' => null, 'isAllDay' => 0, 'status' => 'published', 'categoryColor' => '#3366cc', 'categoryDisplayStyle' => 'background', 'isPublicRow' => 0];
    }
    $day = $day->modify('+7 days');
}
$o = YearPlanner::options(['year' => '2027', 'paper' => $argv[2], 'sheets' => $argv[3], 'way' => $argv[4]], 2027)['options'];
echo '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>'
    . YearPlanner::html($o, $events, [['categoryID' => 1, 'categoryName' => 'Worship', 'color' => '#3366cc', 'displayStyle' => 'background']], ['2027-1' => 'New beginnings'], ['organisation' => 'Selftest Church', 'printed' => '16 December 2026', 'timeFormat' => 'H:i'])
    . '</body></html>';
`;

const SIZES_MM = { A4: [210, 297], A3: [297, 420], A2: [420, 594], A1: [594, 841] };

const CASES = [
    ['A4', 1, 'landscape'], ['A3', 1, 'landscape'], ['A2', 1, 'landscape'], ['A1', 1, 'landscape'],
    ['A4', 1, 'portrait'], ['A4', 2, 'landscape'], ['A4', 4, 'portrait'], ['A4', 6, 'portrait'], ['A3', 2, 'landscape'],
];

/**
 * A value written into script text that the browser will evaluate. JSON.stringify
 * alone leaves `<`, U+2028 and U+2029 as they are, so those are escaped too.
 */
const jsValue = (v) => JSON.stringify(v).replace(/[<>\u2028\u2029]/g,
    (c) => '\\u' + c.charCodeAt(0).toString(16).padStart(4, '0'));

class Browser {
    constructor(ws) {
        this.ws = ws;
        this.next = 1;
        this.waiting = new Map();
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
            const resolver = this.waiting.get(msg.id);
            if (typeof resolver === 'function') {
                this.waiting.delete(msg.id);
                resolver(msg);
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
            this.waiting.set(id, (msg) => {
                if (msg.error !== undefined) {
                    reject(new Error(`${method}: ${msg.error.message}`));
                    return;
                }
                resolve(msg.result);
            });
            this.ws.send(JSON.stringify(frame));
            setTimeout(() => {
                if (this.waiting.has(id) === true) {
                    this.waiting.delete(id);
                    reject(new Error(`${method}: no answer within 20s`));
                }
            }, 20000);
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
        for (let i = 0; i < 100; i += 1) {
            const ready = await this.evaluate(
                `return (location.href === ${jsValue(url)} && document.readyState === "complete") ? 1 : 0;`
            ).catch(() => 0);
            if (ready === 1) { return; }
            await new Promise((r) => setTimeout(r, 100));
        }
        throw new Error(`${url}: the page never finished loading`);
    }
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
    console.log(`Browser: ${browserPath}`);

    const work = await mkdtemp(path.join(tmpdir(), 'year-planner-print-'));
    const profile = path.join(work, 'profile');
    const child = spawn(browserPath, [
        '--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profile}`,
        '--no-first-run', '--no-default-browser-check', '--disable-gpu',
    ], { stdio: 'ignore' });
    const stop = async () => {
        const ended = new Promise((resolve) => {
            child.once('exit', resolve);
            setTimeout(resolve, 5000);
        });
        try { child.kill('SIGTERM'); } catch { /* already gone */ }
        await ended;
        for (let i = 0; i < 20; i += 1) {
            try {
                await rm(work, { recursive: true, force: true });
                return;
            } catch {
                await new Promise((r) => setTimeout(r, 250));
            }
        }
        console.log(`NOTE: could not remove ${work}, please delete it by hand.`);
    };

    try {
        let wsUrl = null;
        for (let i = 0; i < 200; i += 1) {
            try {
                const chosen = (await readFile(path.join(profile, 'DevToolsActivePort'), 'utf8')).split('\n')[0].trim();
                wsUrl = (await (await fetch(`http://127.0.0.1:${Number.parseInt(chosen, 10)}/json/version`)).json()).webSocketDebuggerUrl;
                break;
            } catch { await new Promise((r) => setTimeout(r, 100)); }
        }
        if (wsUrl === null) {
            throw new Error('the browser never opened its debugging port within 20s');
        }
        const socket = new WebSocket(wsUrl);
        await new Promise((resolve, reject) => {
            socket.addEventListener('open', resolve);
            socket.addEventListener('error', () => reject(new Error('could not attach to the browser')));
        });
        const browser = new Browser(socket);
        const target = await browser.send('Target.createTarget', { url: 'about:blank' }, false);
        browser.session = (await browser.send('Target.attachToTarget', { targetId: target.targetId, flatten: true }, false)).sessionId;
        await browser.send('Page.enable');
        await browser.send('Runtime.enable');

        for (const [paper, sheets, way] of CASES) {
            const file = path.join(work, `${paper}-${sheets}-${way}.html`);
            await writeFile(file, execFileSync('php', ['-r', PHP, '--', ROOT, paper, String(sheets), way]));
            await browser.goto(pathToFileURL(file).href);
            const printed = await browser.send('Page.printToPDF', { preferCSSPageSize: true, printBackground: true });
            const pdf = Buffer.from(printed.data, 'base64');
            if (process.env.KEEP_PDF_DIR !== undefined) {
                await writeFile(path.join(process.env.KEEP_PDF_DIR, `browser-${paper}-${sheets}-${way}.pdf`), pdf);
            }
            const pages = (pdf.toString('latin1').match(/\/Type\s*\/Page\b/g) ?? []).length;
            /* The paper too: a browser that does not understand the page size
               prints on its default paper and cuts the right-hand months off,
               which a page count alone would call a pass. */
            const box = /\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)/.exec(pdf.toString('latin1'));
            const [short, long] = SIZES_MM[paper];
            const want = way === 'landscape' ? [long, short] : [short, long];
            const got = box === null ? [0, 0] : [Number(box[1]) * 25.4 / 72, Number(box[2]) * 25.4 / 72];
            check(`${paper} ${way}, ${sheets} sheet${sheets === 1 ? '' : 's'}: the browser prints exactly ${sheets} page${sheets === 1 ? '' : 's'}, on ${paper} ${way}`,
                pages === sheets && Math.abs(got[0] - want[0]) < 2 && Math.abs(got[1] - want[1]) < 2,
                `it printed ${pages}, on ${got.map((n) => Math.round(n)).join(' x ')}mm`);
        }
    } finally {
        await stop();
    }
    console.log(`\n${passed} passed, ${failed} failed`);
    process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error(`REFUSED: ${error.message}`);
    process.exit(2);
});
