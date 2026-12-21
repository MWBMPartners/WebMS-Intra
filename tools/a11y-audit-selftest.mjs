/**
 * -----------------------------------------------------------------------------
 * File:        tools/a11y-audit-selftest.mjs
 * Description: Proves tools/a11y-audit.mjs catches what it says it catches, and
 *              stays quiet on a good page. It serves its own small pages from
 *              node's built-in web server (no portal, no database, no PHP) and
 *              runs the audit against them in a real browser.
 * Package:     Portal\Tools
 * Author:      MWBM Partners Ltd (t/a MWservices)
 * Copyright:   2026-present MWBM Partners Ltd (t/a MWservices) - All Rights Reserved
 * Version:     1.0.0
 * Link:        https://github.com/MWBMPartners/WebMS-Intra/issues/1263
 * -----------------------------------------------------------------------------
 * CASES
 *   good            a tidy page: audit exits 0 and says nothing is wrong.
 *   bad-alt         a picture with no description: axe, exit 1.
 *   bad-name        a button with nothing a screen reader can say: exit 1.
 *   bad-label       a form box with no label: exit 1.
 *   bad-ring        a link whose focus ring is switched off: the keyboard walk, exit 1.
 *   bad-trap        a box that takes focus back whenever Tab leaves it: exit 1.
 *   report-only     the same bad page named in --report-only: printed, exit 0.
 *   no-axe          AXE_PATH points at nothing: the audit REFUSES (exit 2), never "passes".
 * WHAT IT CANNOT PROVE: that the real portal's pages are accessible (that is the
 * audit's job, run against a portal), or anything about a screen reader.
 * Refuses (exit 2) without a Chromium-family browser or axe; never skips.
 * Run: node tools/a11y-audit-selftest.mjs
 * -----------------------------------------------------------------------------
 */
import http from 'node:http';
import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const AUDIT = path.join(HERE, 'a11y-audit.mjs');
// Every control is given room (44px), because axe's target-size rule (WCAG 2.2) would otherwise fail the GOOD page too.
const ROOM = '<style>a, button, input { display: inline-block; min-width: 44px; min-height: 44px; margin: 8px; padding: 6px; box-sizing: border-box; }</style>';
const frame = (body, head = '') => `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Fixture</title>${ROOM}${head}</head><body><main><h1>Fixture page</h1>${body}</main></body></html>`;
const PAGES = {
  '/good': frame('<p>Hello.</p><a href="#x">A link</a> <button type="button">Press</button> <label for="n">Your name</label><input id="n" type="text"><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt="A dot">'),
  '/bad-alt': frame('<img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=">'),
  '/bad-name': frame('<button type="button"></button>'),
  '/bad-label': frame('<input type="text" id="q">'),
  '/bad-ring': frame('<a id="a" href="#x">First</a> <a id="b" href="#y">Second</a>', '<style>a:focus, a:focus-visible { outline: none !important; box-shadow: none !important; }</style>'),
  '/bad-trap': frame('<button id="t" type="button">Stuck</button>', ''
    + '<script>addEventListener("load", function () { var t = document.getElementById("t"); t.addEventListener("blur", function () { setTimeout(function () { t.focus(); }, 0); }); });</script>'),
};

const server = http.createServer((req, res) => {
  const page = PAGES[req.url.split('?')[0]];
  res.writeHead(page ? 200 : 404, { 'Content-Type': 'text/html; charset=utf-8' });
  res.end(page || '<!doctype html><title>no</title>');
});
await new Promise(r => server.listen(0, '127.0.0.1', r));
const base = 'http://127.0.0.1:' + server.address().port;

let pass = 0;
let fail = 0;
function check(what, ok, detail = '') {
  if (ok) { pass++; console.log('  ✓ ' + what); } else { fail++; console.log('  ✗ ' + what + (detail ? '\n      ' + detail : '')); }
}
// ⚠️ ASYNC ON PURPOSE: this process also runs the fixture web server, and a blocking spawn would stop it
//    answering the very audit it is waiting for (the first version hung for ever on exactly that).
function audit(pages, extra = [], env = {}) {
  return new Promise(resolve => {
    const child = spawn(process.execPath, [AUDIT, '--base=' + base, '--pages=' + pages, '--max-tabs=20', ...extra],
      { env: { ...process.env, ...env } });
    let out = '';
    child.stdout.on('data', d => { out += d; });
    child.stderr.on('data', d => { out += d; });
    const timer = setTimeout(() => child.kill('SIGKILL'), 120000);
    child.on('close', code => { clearTimeout(timer); resolve({ code, out }); });
  });
}

const candidates = ['/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  '/usr/bin/microsoft-edge', '/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium', '/usr/bin/chromium-browser'];
if ((process.env.BROWSER_PATH && existsSync(process.env.BROWSER_PATH)) === false && candidates.some(p => existsSync(p)) === false) {
  console.log('REFUSED — no Chromium-family browser found (set BROWSER_PATH).');
  process.exit(2);
}

console.log('\n── a good page');
let r = await audit('/good');
check('good: exit 0', r.code === 0, r.out.slice(-600));
check('good: says nothing is wrong', r.out.includes('no accessibility problems found'), r.out.slice(-600));
check('good: really walked the keyboard', /Tab stops walked: [3-9]/.test(r.out), r.out.slice(-400));

console.log('\n── faults the audit must catch');
r = await audit('/bad-alt');
check('bad-alt: exit 1 and axe names it', r.code === 1 && r.out.includes('image-alt'), r.out.slice(-600));
r = await audit('/bad-name');
check('bad-name: exit 1 and axe names it', r.code === 1 && r.out.includes('button-name'), r.out.slice(-600));
r = await audit('/bad-label');
check('bad-label: exit 1 and axe names it', r.code === 1 && r.out.includes('label'), r.out.slice(-600));
r = await audit('/bad-ring');
check('bad-ring: exit 1 by the keyboard walk', r.code === 1 && r.out.includes('no focus ring'), r.out.slice(-600));
r = await audit('/bad-trap');
check('bad-trap: exit 1 by the keyboard walk', r.code === 1 && r.out.includes('keyboard trap'), r.out.slice(-600));

console.log('\n── report-only and refusing');
r = await audit('/bad-alt', ['--report-only=/bad-alt']);
check('report-only: exit 0, still printed', r.code === 0 && r.out.includes('[report only]') && r.out.includes('image-alt'), r.out.slice(-600));
r = await audit('/good', [], { AXE_PATH: '/nonexistent/axe.min.js' });
check('no axe: REFUSES with exit 2', r.code === 2 && r.out.includes('REFUSED'), r.out.slice(-400));

server.close();
console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
