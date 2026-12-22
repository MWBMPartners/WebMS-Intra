/**
 * -----------------------------------------------------------------------------
 * File:        tools/a11y-audit.mjs
 * Description: Looks at real pages in a real browser for what stops a person
 *              using them with a keyboard or a screen reader. Two parts:
 *                1. axe (a free, open-source accessibility checker) is run on
 *                   the page and reports problems such as a picture with no
 *                   description, a button with no name, a form box with no
 *                   label, or text that is hard to read.
 *                2. A keyboard-only walk: the Tab key is pressed again and
 *                   again, and every place focus lands is checked. Can the
 *                   control be seen? Does it show where you are (a ring)? Does
 *                   it have a name a screen reader can say? Does focus get
 *                   stuck? Is anything you can click unreachable by Tab?
 * Package:     Portal\Tools
 * Author:      MWBM Partners Ltd (t/a MWservices)
 * Copyright:   2026-present MWBM Partners Ltd (t/a MWservices) - All Rights Reserved
 * Version:     1.0.0
 * Link:        https://github.com/MWBMPartners/WebMS-Intra/issues/1263
 * -----------------------------------------------------------------------------
 *
 * WHERE axe COMES FROM (D-279)
 *   ONE pinned copy is kept at tools/vendor/axe-core/axe.min.js (axe-core
 *   4.14.1, with its licence beside it). It is used by TESTS ONLY and is never
 *   part of the installation package: tools/package/check-package.py refuses
 *   it anywhere in a package. To use another copy, set AXE_PATH or pass
 *   --axe=PATH. If no copy can be read this script REFUSES (exit 2); it never
 *   carries on without axe and calls the result clean.
 *   To fetch a fresh copy:  npm pack axe-core@4.14.1  then take axe.min.js
 *   and LICENSE out of the tarball's package/ folder.
 *
 * USAGE
 *   node tools/a11y-audit.mjs --base=http://127.0.0.1:9090 [--cookie=NAME=VALUE]
 *        [--pages=/login,/,/calendar,...] [--event=ID] [--door=URL]
 *        [--report-only=/noticeboard,...] [--browser=PATH] [--axe=PATH]
 *        [--widths=1280] [--max-tabs=150] [--port=N] [--deadline=MS]
 *   Default pages: sign-in, dashboard, calendar, an event page (with --event),
 *   the prayer request form, announcements, account notifications, the help
 *   index, and the public door's page (with --door, a full address).
 *
 * GATING AND REPORT-ONLY
 *   Findings on a page listed in --report-only (the noticeboard, until its own
 *   accessibility work is done, #1263 B5) are printed but never fail the run.
 *   On every other page: an axe "serious" or "critical" finding, or a keyboard
 *   finding marked below as a PROBLEM, fails the run (exit 1). axe findings of
 *   lesser weight are warnings, because some of them are matters of taste.
 *
 * WHAT IT CANNOT DO, said plainly
 *   * axe finds roughly a third to a half of accessibility problems. A clean
 *     run does not mean the page works with a screen reader; it means the
 *     machine-checkable half is clean. Reading order, whether a label MAKES
 *     SENSE, and whether a screen reader announces a change need a person.
 *   * Colour contrast is checked by axe only where it can work out the colour
 *     behind the text; text over a picture is reported "incomplete" and is
 *     listed as a warning, not judged.
 *   * It does not drive pointer-only or touch-only controls beyond looking for
 *     things that can be clicked but cannot be reached by Tab (a heuristic,
 *     reported as a WARNING, because it also finds harmless things).
 *   * The keyboard walk presses Tab only. It does not operate a menu, a dialog
 *     or a date picker; it cannot tell whether Escape closes one.
 *   * It needs a browser of the Chromium family and node 22 or newer (built-in
 *     WebSocket). Nothing is installed.
 *   * A page behind a sign-in needs --cookie, or its sign-in page is audited
 *     and mistaken for it. Pages that answer with a redirect to the sign-in
 *     page are reported as such.
 * -----------------------------------------------------------------------------
 */

import { spawn } from 'node:child_process';
import { mkdirSync, readFileSync, rmSync, existsSync } from 'node:fs';
import { argv, exit } from 'node:process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import os from 'node:os';

function arg(name, fallback = null) {
  const hit = argv.find(a => a.startsWith('--' + name + '='));
  return hit ? hit.slice(name.length + 3) : fallback;
}

if (typeof WebSocket === 'undefined') {
  console.error('FAIL: this node has no built-in WebSocket (node 22 or newer is needed); node here is ' + process.version + '.');
  exit(2);
}

const HERE = path.dirname(fileURLToPath(import.meta.url));
const BASE = arg('base', 'http://127.0.0.1:9090');
const COOKIE = arg('cookie');
const MAX_TABS = Number(arg('max-tabs', '150'));
const WIDTH = Number(arg('widths', '1280'));
const PORT = Number(arg('port', String(9550 + (process.pid % 100))));
const EVENT = arg('event');
const DOOR = arg('door');
const DEFAULT_PAGES = ['/login', '/', '/calendar', '/prayer-requests/submit', '/announcements',
  '/account/notifications', '/help', '/noticeboard'];
const REPORT_ONLY = (arg('report-only') || '/noticeboard,/noticeboard/foyer').split(',').map(s => s.trim()).filter(Boolean);

const PAGES = (arg('pages') ? arg('pages').split(',').map(s => s.trim()).filter(Boolean) : [
  ...DEFAULT_PAGES,
  ...(EVENT ? ['/calendar/event?id=' + encodeURIComponent(EVENT)] : []),
  ...(DOOR ? [DOOR] : []),
]);

const BROWSER_CANDIDATES = [
  '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  '/usr/bin/microsoft-edge', '/usr/bin/google-chrome', '/usr/bin/google-chrome-stable',
  '/usr/bin/chromium', '/usr/bin/chromium-browser',
];
const BROWSER = arg('browser') || process.env.BROWSER_PATH || BROWSER_CANDIDATES.find(p => existsSync(p)) || '';

// 🧪 The one pinned copy of axe (tests only; never in the package). A path may be given.
const AXE_PATH = arg('axe') || process.env.AXE_PATH || path.join(HERE, 'vendor', 'axe-core', 'axe.min.js');
let AXE_SOURCE = '';
try {
  AXE_SOURCE = readFileSync(AXE_PATH, 'utf8');
} catch {
  console.error('REFUSED: axe could not be read at ' + AXE_PATH + '.');
  console.error('         Put axe.min.js there, or point AXE_PATH (or --axe=) at a copy. To fetch one:');
  console.error('         npm pack axe-core@4.14.1   then copy package/axe.min.js. This audit never runs without axe.');
  exit(2);
}
if (AXE_SOURCE.includes('axe.run') === false) {
  console.error('REFUSED: ' + AXE_PATH + ' does not look like axe (no axe.run in it).');
  exit(2);
}
if (BROWSER === '' || existsSync(BROWSER) === false) {
  console.error('REFUSED: no Chromium-family browser found. Set BROWSER_PATH or pass --browser=PATH.');
  exit(2);
}

let LIVE_CHILD = null;
let LIVE_PROFILE = null;
function closeBrowser() {
  if (LIVE_CHILD !== null) { try { LIVE_CHILD.kill('SIGKILL'); } catch { /* gone */ } LIVE_CHILD = null; }
  if (LIVE_PROFILE !== null) {
    try { rmSync(LIVE_PROFILE, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 }); } catch { /* fine */ }
    LIVE_PROFILE = null;
  }
}
for (const sig of ['SIGINT', 'SIGTERM', 'SIGHUP']) { process.on(sig, () => { closeBrowser(); process.exit(130); }); }
process.on('exit', closeBrowser);
process.on('uncaughtException', e => { console.error('FAIL: ' + (e && e.message ? e.message : e)); closeBrowser(); process.exit(2); });
const deadline = setTimeout(() => { console.error('FAIL: the audit passed its deadline.'); closeBrowser(); process.exit(2); }, Number(arg('deadline', '600000')));
deadline.unref();

async function startBrowser(profileDir) {
  const child = spawn(BROWSER, [
    '--headless', '--disable-gpu', '--no-sandbox', '--hide-scrollbars',
    '--remote-debugging-port=' + PORT, '--user-data-dir=' + profileDir, 'about:blank',
  ], { stdio: 'ignore', detached: false });
  for (let i = 0; i < 60; i++) {
    // Only accept the browser WE started (a leftover on the same port would answer otherwise).
    if (child.exitCode !== null) { throw new Error('the browser exited immediately (code ' + child.exitCode + ').'); }
    try {
      const r = await fetch('http://127.0.0.1:' + PORT + '/json/version');
      if (r.ok) { return { child, version: (await r.json()).Browser }; }
    } catch { /* not up yet */ }
    await new Promise(r => setTimeout(r, 500));
  }
  throw new Error('the browser did not answer on port ' + PORT + ' within 30 seconds.');
}

async function connect(wsUrl) {
  const ws = new WebSocket(wsUrl);
  let id = 0;
  const waiting = new Map();
  const events = [];
  await new Promise((res, rej) => { ws.onopen = res; ws.onerror = rej; });
  ws.onmessage = e => {
    const m = JSON.parse(e.data);
    if (m.id && waiting.has(m.id)) { waiting.get(m.id)(m); waiting.delete(m.id); }
    else if (m.method) { events.push(m); }
  };
  const send = (method, params = {}, sessionId) => new Promise(res => {
    const n = ++id;
    waiting.set(n, res);
    ws.send(JSON.stringify({ id: n, method, params, ...(sessionId ? { sessionId } : {}) }));
  });
  return { ws, send, events };
}

// 🔍 Describes where focus is now. Runs INSIDE the page. No backticks: it sits in a template literal.
const DESCRIBE_FOCUS = `(() => {
  const el = document.activeElement;
  if (!el || el === document.body || el === document.documentElement) { return { none: true }; }
  const r = el.getBoundingClientRect();
  const cs = getComputedStyle(el);
  const lab = el.labels && el.labels.length ? Array.from(el.labels).map(l => l.textContent).join(' ') : '';
  const byId = id => { const x = document.getElementById(id); return x ? x.textContent : ''; };
  const named = (el.getAttribute('aria-label') || '')
    || (el.getAttribute('aria-labelledby') || '').split(/\\s+/).map(byId).join(' ')
    || lab || el.getAttribute('title') || el.getAttribute('alt')
    || (el.tagName === 'INPUT' && ['button', 'submit', 'reset'].includes(el.type) ? el.value : '')
    || (el.innerText || el.textContent || '')
    || (el.querySelector('img[alt]') ? el.querySelector('img[alt]').getAttribute('alt') : '')
    || (el.querySelector('svg title') ? el.querySelector('svg title').textContent : '');
  const outlined = cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0;
  const shadowed = cs.boxShadow && cs.boxShadow !== 'none';
  // Is the middle of the control actually the control (not covered by a sticky bar or an overlay)?
  const cx = Math.min(Math.max(r.left + r.width / 2, 0), window.innerWidth - 1);
  const cy = Math.min(Math.max(r.top + r.height / 2, 0), window.innerHeight - 1);
  const top = document.elementFromPoint(cx, cy);
  // Only judged where the MIDDLE of the control is really on screen: a control scrolled half out of view has its
  // middle clamped to the screen's edge, and whatever sits there is not "covering" it.
  const middleOnScreen = r.left + r.width / 2 >= 0 && r.left + r.width / 2 < window.innerWidth
    && r.top + r.height / 2 >= 0 && r.top + r.height / 2 < window.innerHeight;
  const covered = middleOnScreen && top !== null && top !== el && el.contains(top) === false && top.contains(el) === false;
  const coveredBy = covered ? top.tagName.toLowerCase() + (typeof top.className === 'string' && top.className.trim() ? '.' + top.className.trim().split(/\\s+/).slice(0, 2).join('.') : '') : '';
  // A number for THIS element in document order, so two different cells that share a class and a name are not taken for one.
  const idx = Array.prototype.indexOf.call(document.querySelectorAll('*'), el);
  const inView = r.bottom > 0 && r.right > 0 && r.top < window.innerHeight && r.left < window.innerWidth;
  const sel = el.tagName.toLowerCase() + (el.id ? '#' + el.id : '')
    + (typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\\s+/).slice(0, 2).join('.') : '');
  return {
    none: false, sel, tag: el.tagName.toLowerCase(), type: el.getAttribute('type') || '',
    role: el.getAttribute('role') || '', name: String(named).replace(/\\s+/g, ' ').trim().slice(0, 60),
    w: Math.round(r.width), h: Math.round(r.height), outlined, shadowed, covered, coveredBy, inView, idx,
    hidden: cs.visibility === 'hidden' || cs.display === 'none' || (r.width === 0 && r.height === 0),
  };
})()`;

// 🖱️ Things a mouse can use but Tab cannot reach: a clickable box that is not a link, button or form control, has
// no tabindex and holds nothing focusable. Heuristic: reported as a WARNING only.
const FIND_UNREACHABLE = `(() => {
  const focusable = 'a[href], button, input:not([type=hidden]), select, textarea, summary, [tabindex], [contenteditable=true]';
  const out = [];
  for (const el of document.body.querySelectorAll('*')) {
    if (el.matches(focusable) || el.closest('[aria-hidden=true]')) continue;
    const cs = getComputedStyle(el);
    if (cs.cursor !== 'pointer' || cs.display === 'none' || cs.visibility === 'hidden') continue;
    const r = el.getBoundingClientRect();
    if (r.width < 4 || r.height < 4) continue;
    if (el.closest(focusable) || el.querySelector(focusable)) continue;
    // A label is operable through its control.
    if (el.tagName === 'LABEL' || el.closest('label')) continue;
    out.push(el.tagName.toLowerCase() + (typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\\s+/).slice(0, 2).join('.') : ''));
    if (out.length >= 6) break;
  }
  return out;
})()`;

async function runAxe(send, sessionId) {
  await send('Runtime.evaluate', { expression: AXE_SOURCE, returnByValue: true }, sessionId);
  const r = await send('Runtime.evaluate', {
    expression: `axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] },
      resultTypes: ['violations', 'incomplete'] }).then(res => ({
        violations: res.violations.map(v => ({ id: v.id, impact: v.impact, help: v.help,
          nodes: v.nodes.slice(0, 3).map(n => n.target.join(' ')
            + (n.any && n.any[0] && n.any[0].data && n.any[0].data.contrastRatio
              ? ' [' + n.any[0].data.contrastRatio + ':1, ' + n.any[0].data.fgColor + ' on ' + n.any[0].data.bgColor + ']' : '')),
          count: v.nodes.length })),
        incomplete: res.incomplete.map(v => ({ id: v.id, help: v.help, count: v.nodes.length })),
      }))`,
    returnByValue: true, awaitPromise: true,
  }, sessionId);
  if (!r.result || !r.result.result || r.result.result.value === undefined) {
    const why = r.result && r.result.exceptionDetails ? r.result.exceptionDetails.text : 'no answer';
    throw new Error('axe did not run on the page (' + why + ')');
  }
  return r.result.result.value;
}

async function pressTab(send, sessionId, shift = false) {
  const base = { key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9, modifiers: shift ? 8 : 0 };
  await send('Input.dispatchKeyEvent', { type: 'rawKeyDown', ...base }, sessionId);
  await send('Input.dispatchKeyEvent', { type: 'keyUp', ...base }, sessionId);
}

async function main() {
  const profile = path.join(os.tmpdir(), 'a11y-audit-' + process.pid);
  mkdirSync(profile, { recursive: true });
  LIVE_PROFILE = profile;
  const { child, version } = await startBrowser(profile);
  LIVE_CHILD = child;
  const ver = await (await fetch('http://127.0.0.1:' + PORT + '/json/version')).json();
  const { send, events } = await connect(ver.webSocketDebuggerUrl);
  const { targetId } = (await send('Target.createTarget', { url: 'about:blank' })).result;
  const { sessionId } = (await send('Target.attachToTarget', { targetId, flatten: true })).result;
  await send('Page.enable', {}, sessionId);
  await send('Runtime.enable', {}, sessionId);
  await send('Network.enable', {}, sessionId);
  await send('Page.setBypassCSP', { enabled: true }, sessionId); // so axe can be put into a page with a strict policy
  await send('Emulation.setDeviceMetricsOverride', { width: WIDTH, height: 900, deviceScaleFactor: 1, mobile: false }, sessionId);
  if (COOKIE) {
    const [name, ...rest] = COOKIE.split('=');
    await send('Network.setCookie', { name, value: rest.join('='), domain: new URL(BASE).hostname, path: '/' }, sessionId);
  }

  const problems = [];     // fail the run (gating pages)
  const warnings = [];     // printed, never fail
  const reportOnly = [];   // findings on report-only pages: printed, never fail
  let measured = 0;
  let stopsTotal = 0;

  for (const page of PAGES) {
    const isReportOnly = REPORT_ONLY.some(p => page === p || page.startsWith(p + '/') || page.startsWith(p + '?'));
    const sink = (isProblem, text) => (isReportOnly ? reportOnly : (isProblem ? problems : warnings)).push((isReportOnly ? '[report only] ' : '') + text);
    const url = /^https?:\/\//.test(page) ? page : BASE + page;
    events.length = 0;
    const nav = await send('Page.navigate', { url }, sessionId);
    if (nav.result && nav.result.errorText) { problems.push(`${page}: the page did not load — ${nav.result.errorText}`); continue; }
    await Promise.race([
      new Promise(res => { const t0 = Date.now(); const poll = setInterval(() => {
        if (events.some(e => e.method === 'Page.loadEventFired') || Date.now() - t0 > 15000) { clearInterval(poll); res(); }
      }, 100); }),
      new Promise(res => setTimeout(res, 15000)),
    ]);
    await new Promise(r => setTimeout(r, 300));

    // Did this really become the page asked for? A page that sent us to the sign-in page is not the page.
    const here = (await send('Runtime.evaluate', { expression: 'location.pathname + location.search', returnByValue: true }, sessionId)).result.result.value;
    const wasAsked = /^https?:\/\//.test(page) ? page : page;
    if (/^\/login/.test(here) === true && /^\/login/.test(wasAsked) === false) {
      problems.push(`${page}: sent to the sign-in page instead — give --cookie so this page can be audited`);
      continue;
    }
    measured++;

    // ── 1. axe ────────────────────────────────────────────────────────────────
    let ax;
    try { ax = await runAxe(send, sessionId); } catch (e) { problems.push(`${page}: ${e.message}`); continue; }
    for (const v of ax.violations) {
      const weighty = v.impact === 'serious' || v.impact === 'critical';
      sink(weighty, `${page}: axe ${v.impact} — ${v.id}: ${v.help} (${v.count} place${v.count === 1 ? '' : 's'}) e.g. ${v.nodes.join(' | ')}`.slice(0, 400));
    }
    for (const inc of ax.incomplete) {
      warnings.push(`${page}: axe could not decide — ${inc.id}: ${inc.help} (${inc.count}); a person should look`);
    }

    // ── 2. keyboard-only walk ─────────────────────────────────────────────────
    // Start from the top of the page, with nothing focused.
    await send('Runtime.evaluate', { expression: 'window.scrollTo(0,0); if (document.activeElement && document.activeElement.blur) document.activeElement.blur();' }, sessionId);
    const seen = [];
    let sameCount = 0;
    let last = '';
    let lostTo = 0;
    let first = null;
    let cycled = false;
    for (let i = 0; i < MAX_TABS; i++) {
      await pressTab(send, sessionId);
      await new Promise(r => setTimeout(r, 30));
      let d = (await send('Runtime.evaluate', { expression: DESCRIBE_FOCUS, returnByValue: true }, sessionId)).result.result.value;
      if (d === undefined) { break; }
      // A control that slides in (the skip link has a 0.15 second transition) is measured mid-move at 30ms and looks
      // covered or off-screen. Anything that looks wrong gets ONE more look after the move has finished.
      if (d.none === false && (d.covered === true || d.inView === false || (d.outlined === false && d.shadowed === false))) {
        await new Promise(r => setTimeout(r, 300));
        d = (await send('Runtime.evaluate', { expression: DESCRIBE_FOCUS, returnByValue: true }, sessionId)).result.result.value || d;
        if (d.none === true) { lostTo++; continue; }
      }
      if (d.none === true) {
        // Focus went to the browser's own bar, or to nowhere. At the very end of a page that is normal; in the middle it is a loss.
        lostTo++;
        if (seen.length > 0 && lostTo > 1) { break; }
        continue;
      }
      if (first === null) { first = d.idx + '|' + d.sel + '|' + d.name; }
      const key = d.idx + '|' + d.sel + '|' + d.name;
      if (seen.length > 3 && key === first) { cycled = true; break; }
      if (key === last) { sameCount++; } else { sameCount = 0; }
      last = key;
      seen.push(d);
      // A date or time box holds several parts (day, month, year, a picker button) and Tab steps through each of
      // them inside the ONE element, so it may legitimately take several presses to leave it. Not a trap.
      const multiPart = ['date', 'time', 'datetime-local', 'month', 'week'].includes(d.type);
      if (sameCount >= (multiPart ? 6 : 2)) {
        sink(true, `${page}: keyboard trap — focus stayed on ${d.sel} through three Tab presses`);
        break;
      }
    }
    stopsTotal += seen.length;
    if (seen.length === 0) {
      sink(true, `${page}: Tab reached nothing at all`);
    }
    const noRing = seen.filter(d => d.outlined === false && d.shadowed === false && d.hidden === false);
    const noName = seen.filter(d => d.name === '' && d.hidden === false && !(d.tag === 'input' && ['hidden'].includes(d.type)));
    const covered = seen.filter(d => d.covered === true && d.hidden === false);
    const invisible = seen.filter(d => d.hidden === true);
    if (noRing.length > 0) {
      sink(true, `${page}: ${noRing.length} control(s) show no focus ring when reached by Tab — e.g. ${[...new Set(noRing.map(d => d.sel))].slice(0, 3).join(', ')}`);
    }
    if (noName.length > 0) {
      sink(true, `${page}: ${noName.length} control(s) reached by Tab have no name a screen reader can say — e.g. ${[...new Set(noName.map(d => d.sel))].slice(0, 3).join(', ')}`);
    }
    if (covered.length > 0) {
      sink(false, `${page}: ${covered.length} control(s) were covered by something else when focused (a sticky bar?) — e.g. ${[...new Set(covered.map(d => d.sel + ' (under ' + d.coveredBy + ')'))].slice(0, 3).join(', ')}`);
    }
    if (invisible.length > 0) {
      sink(false, `${page}: ${invisible.length} control(s) took focus while hidden or empty — e.g. ${[...new Set(invisible.map(d => d.sel))].slice(0, 3).join(', ')}`);
    }
    if (cycled === false && seen.length >= MAX_TABS) {
      warnings.push(`${page}: ${MAX_TABS} Tab presses did not reach the end of the page; raise --max-tabs to walk the rest`);
    }
    const unreachable = (await send('Runtime.evaluate', { expression: FIND_UNREACHABLE, returnByValue: true }, sessionId)).result.result.value || [];
    if (unreachable.length > 0) {
      warnings.push(`${page}: clickable but not reachable by Tab (heuristic) — ${unreachable.join(', ')}`);
    }
  }

  closeBrowser();
  console.log(`Browser: ${version}`);
  console.log(`axe: ${AXE_PATH}`);
  console.log(`Pages asked: ${PAGES.length}   Audited: ${measured}   Tab stops walked: ${stopsTotal}`);
  console.log('');
  if (problems.length === 0) { console.log('✓ no accessibility problems found on the gating pages'); }
  else { console.log(`✗ ${problems.length} problem(s):`); for (const p of problems) console.log('   ' + p); }
  if (reportOnly.length > 0) {
    console.log(`\n${reportOnly.length} finding(s) on report-only pages (they do not fail the run):`);
    for (const w of reportOnly) console.log('   ' + w);
  }
  if (warnings.length > 0) {
    console.log(`\n${warnings.length} warning(s) (a human should look):`);
    for (const w of warnings) console.log('   ' + w);
  }
  console.log('\nThis finds the machine-checkable part only: it is not a screen-reader test.');
  if (measured === 0) { console.log('\nFAIL: nothing was audited, so this run proved nothing.'); exit(2); }
  exit(problems.length === 0 ? 0 : 1);
}

main().catch(e => { console.error('FAIL: ' + (e && e.message ? e.message : e)); closeBrowser(); exit(2); });
