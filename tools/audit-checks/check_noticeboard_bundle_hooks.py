#!/usr/bin/env python3
"""
The noticeboard's share hooks are live on both sides (#1257).

Path: tools/audit-checks/check_noticeboard_bundle_hooks.py

WHY THIS EXISTS
---------------
A notice's share link and its QR picture used to be built by the board's own
script from the page's address, which is the SIGNED-IN members' page even for a
notice that is public. The fix has two halves that only work together:

  1. the generated board script (web/public_html/assets/noticeboard/
     noticeboard.noeval.js, hand-edits 16 and 17) asks the page's
     `window.NoticeboardHost.shareUrl(id)` / `.shareNote(id)` first;
  2. web/_apps/noticeboard/index.php hands the board those two functions.

Lose either half and NOTHING LOOKS BROKEN: the board falls back to the old
code and quietly shares the members-only address again. The bundle is
GENERATED, so a regenerate that drops a hand-edit is the likely way it goes.

WHAT IT CHECKS (comments removed first, so a note that mentions the call does
not count)
  - in the bundle's `shareUrl()` there is a LIVE call `h.shareUrl(` BEFORE the
    first `location.href` (the old fallback), and no `if (false` / `&& false`
    in front of it; the same for `shareNote()` and `h.shareNote(`;
  - in index.php there is a live `shareUrl: function` and `shareNote: function`
    property whose body returns something (not nothing, not an empty string
    only) and holds no `if (false`.

WHAT IT CANNOT SEE: whether the call RUNS (a conditional that is never true but
is not a literal `false`), or what the functions return at run time. The browser
test tools/noticeboard-board-browser-selftest.mjs drives the bundle with and
without the host function; the PHP side of the address is driven by
tools/public-door-selftest.php.

Usage: python3 tools/audit-checks/check_noticeboard_bundle_hooks.py [--self-test]
"""
from __future__ import annotations

import os
import re
import sys

REPO = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
BUNDLE = os.path.join(REPO, "web", "public_html", "assets", "noticeboard", "noticeboard.noeval.js")
PAGE = os.path.join(REPO, "web", "_apps", "noticeboard", "index.php")


def strip_comments(text: str) -> str:
    """Remove // and /* */ comments, stepping over quoted strings and template text."""
    out = []
    i, n = 0, len(text)
    quote = ""
    while i < n:
        c = text[i]
        if quote:
            out.append(c)
            if c == "\\" and i + 1 < n:
                out.append(text[i + 1])
                i += 2
                continue
            if c == quote:
                quote = ""
            i += 1
            continue
        if c == "/" and i + 1 < n and text[i + 1] == "/":
            while i < n and text[i] != "\n":
                i += 1
            continue
        if c == "/" and i + 1 < n and text[i + 1] == "*":
            end = text.find("*/", i + 2)
            i = n if end < 0 else end + 2
            continue
        if c in "'\"`":
            quote = c
        out.append(c)
        i += 1
    return "".join(out)


def body_after(code: str, opener: re.Pattern) -> str | None:
    """The text between the braces that follow the first match of opener."""
    m = opener.search(code)
    if m is None:
        return None
    i = code.find("{", m.end() - 1)
    if i < 0:
        return None
    depth, quote, j, n = 0, "", i, len(code)
    while j < n:
        c = code[j]
        if quote:
            if c == "\\":
                j += 2
                continue
            if c == quote:
                quote = ""
        elif c in "'\"`":
            quote = c
        elif c == "{":
            depth += 1
        elif c == "}":
            depth -= 1
            if depth == 0:
                return code[i + 1 : j]
        j += 1
    return None


DEAD = re.compile(r"if\s*\(\s*(false|0)\s*\)|&&\s*false\b|false\s*&&|\|\|\s*true\b")


# Hand-edits 28 to 37 (#1257, B2): things the template or script must keep carrying. Each needle is searched
# in the bundle with comments removed; the self-test removes each one in turn and requires a complaint.
B2_NEEDLES = (
    ("29 columns shrink to the screen", "min({{ colWidthStyle }}, 100%)"),
    ("30 the drawer lists every notice (host loads ended ones too)", "loadAll("),
    ("30 the drawer list is drawn", "{{ drawerList }}"),
    ("31 an unsaved form tells the page-wide warning", "PortalWarnUnsaved"),
    ("31 the in-page discard question", "Discard this notice?"),
    ("32 upload hints come from the host", "uploadLimits"),
    ("32 pictures can be dropped", "onDrop"),
    ("32 pictures can be pasted", "onPaste"),
    ("33 a video card shows a play mark", "data-play-mark"),
    ("34 the describe-the-picture field", "f_altText"),
    ("35 the details field", "f_details"),
    ("35 details are drawn as text", "{{ sel.details }}"),
    ("36 save as draft", "data-save-draft"),
    ("36 the draft badge", "data-draft-badge"),
    ("37 the PDF link asks the host", "pdfUrl("),
    ("28 the visible new-tab wording", "(opens in a new tab)"),
)


# Hand-edits 38 to 43 (#1257, B3): add to calendar, undo, the details strip, search and day chips, counting and the
# put-back picture note. Same rule as above: each needle is searched with comments removed, and the self-test removes
# each one in turn and requires a complaint.
B3_NEEDLES = (
    ("38 add to calendar asks the host's own file", "h.icsUrl("),
    ("38 the calendar link is drawn", "data-ics-link"),
    ("38 the in-browser fallback button is drawn", "data-ics-button"),
    ("39 undo asks the host to put the notice back", "h.restorePoster("),
    ("39 the undo button is drawn", "data-undo-button"),
    ("40 the details strip is drawn", "data-notice-strip"),
    ("40 the strip's Edit", "data-strip-edit"),
    ("40 the strip's Remove", "data-strip-remove"),
    ("41 the search box is drawn", "data-nb-search"),
    ("41 the Today / This week chips are drawn", "data-nb-when"),
    ("41 the day badge is drawn", "data-day-badge"),
    ("41 the search filters on title, sub-label and place", "[d.title, d.kicker, d.location]"),
    ("41 Today uses the portal's dayWord", "d.dayWord === 'today'"),
    ("42 an opening is counted", "this.count('open'"),
    ("42 an event-link click is counted", "this.count('link'"),
    ("42 a calendar download is counted", "this.count('ics'"),
    ("43 a cleared-away picture is said so", "data-picture-gone"),
)


# Hand-edits 45 and 46 (#1257, B5): keyboard and screen-reader access, and the board's words. Same rule as above: each
# needle is searched with comments removed, and the self-test removes each one in turn and requires a complaint.
B5_NEEDLES = (
    ("45 the opened notice is a modal dialog layer", 'data-nb-layer=\\"detail\\" role=\\"dialog\\" aria-modal=\\"true\\"'),
    ("45 the sign-in is a modal dialog layer", 'data-nb-layer=\\"auth\\" role=\\"dialog\\" aria-modal=\\"true\\"'),
    ("45 the editor drawer is a modal dialog layer", 'data-nb-layer=\\"admin\\" role=\\"dialog\\" aria-modal=\\"true\\"'),
    ("45 the discard question is a layer", 'data-nb-layer=\\"discard\\"'),
    ("45 the layers are found top-down (discard first)", "['discard', 'auth', 'admin', 'detail']"),
    ("45 Tab is kept inside the top layer", "e.key === 'Tab'"),
    ("45 Tab wraps from the last control to the first", "f[0].focus()"),
    ("45 focus goes back to what opened a layer", "back.focus()"),
    ("45 focus moves into a layer when it opens", "this._lfocus = nm"),
    ("45 the discard question takes focus on Keep editing", "[data-keep-editing]"),
    ("45 Enter and Space press a button that is not a <button>", "t.click()"),
    ("45 arrow keys move between cards", "'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'"),
    ("45 the wall is one tab stop", "c === stop ? '0' : '-1'"),
    ("45 cards are announced as opening a dialog", "aria-haspopup"),
    ("45 a polite live region", "'aria-live', 'polite'"),
    ("45 a removal is said aloud", "this.tr('Removed.') + ' ' + this.tr('Undo')"),
    ("45 the number of notices is said aloud", "this.tr('{n} notices', { n })"),
    ("45 results are said aloud (flash)", "this.announce(msg)"),
    ("45 the category chips say whether they are chosen", 'aria-pressed=\\"{{ c.pressed }}\\"'),
    ("45 the colour choices have names and a state", 'aria-label=\\"{{ sw.label }}\\" aria-pressed=\\"{{ sw.pressed }}\\"'),
    ("45 the wall is a labelled region", 'role=\\"region\\" aria-label=\\"Notices\\"'),
    ("45 the board marks itself for less motion", "'nb-reduce'"),
    ("46 a notice's own words are never translated", "data-nb-user"),
    ("46 only the chrome inside a notice is translated", "data-nb-chrome"),
    ("46 the words come from the host", "h.words"),
    ("46 text nodes are translated as text", "n.nodeValue = r"),
    ("46 labels are translated", "['aria-label', 'title', 'placeholder', 'alt']"),
    ("46 the removal question is translated", "this.tr('Remove “{x}” from the board?"),
    ("46 the drawer heading is translated", "this.tr('On the board ({n})'"),
    # 47: the skip's WHOLE condition, and where it is asked. Replacing it with `const u = null` (so nothing is ever skipped) must fail.
    ("47 the skip asks for a data-nb-user ancestor, and lets chrome inside it through", "const skip = (el) => { const u = el.closest('[data-nb-user]'); if (!u) return false; const c = el.closest('[data-nb-chrome]'); return !(c && u.contains(c)); };"),
    ("47 text nodes inside a notice's own words are skipped", "if (!pe || pe.closest('script,style,textarea') || skip(pe)) continue;"),
    ("47 labels inside a notice's own words are skipped", "if (skip(el)) return;"),
    ("47 an element whose NAME alone is somebody's words keeps that attribute", "const own = ' ' + (el.getAttribute('data-nb-user-attrs') || '') + ' ';"),
    ("47 ...and the pass honours it", "if (own.indexOf(' ' + a + ' ') >= 0) return;"),
    ("47 the opened notice's dialog name is the notice's own words", 'aria-label=\\"{{ sel.title }}\\" data-nb-user-attrs=\\"aria-label\\"'),
    ("47 the notice's details are marked", "<div data-notice-details data-nb-user "),
    ("47 the place in the strip is marked", "<span data-strip-where data-nb-user>"),
    ("47 the board name in the footer is marked", "<span data-nb-user>{{ boardTitle }}</span>"),
    ("47 the board heading is marked", "<div data-nb-user style=\\\"font-family:'Bricolage Grotesque'"),
    ("47 the sub-heading is marked", "<div data-nb-user style=\\\"font-family:'IBM Plex Mono', monospace; color:{{ textColour }}"),
    ("47 only category chips (not All) are marked", '<sc-if value=\\"{{ c.isCat }}\\" hint-placeholder-val=\\"{{ false }}\\"><span data-nb-user>{{ c.label }}</span></sc-if>'),
    ("47 the category chip knows which it is", "isAll: c === 'All', isCat: c !== 'All',"),
    ("47 category options are marked", "<option data-nb-user value="),
    ("47 the picture's alt is marked", "{ src: p.image, 'data-nb-user': '', alt:"),
    ("47 the file name in the editor is marked", "<span data-nb-user>{{ f_mediaLabel }}</span>"),
)

# 47: wherever the opened notice or the editor's preview prints a notice's own words in a block of its own, that block carries data-nb-user.
OWN_WORDS_BLOCK = re.compile(r"<div((?: [^>]*?)?)>\{\{ ((?:sel|pv)\.(?:kicker|title|dateLabel|location)) \}\}</div>")


def b5_problems(code: str, raw: str) -> list[str]:
    problems = []
    for what, needle in B5_NEEDLES:
        hay = raw if "\\\"" in needle else code
        if needle not in hay:
            problems.append("bundle: " + what + " (`" + needle + "` is gone)")
    # 47: no block printing the opened notice's or the preview's own words is left unmarked.
    for m in OWN_WORDS_BLOCK.finditer(raw):
        if "data-nb-user" not in m.group(1):
            problems.append("bundle: `{{ " + m.group(2) + " }}` is printed without data-nb-user (a notice's own words would be translated)")
    # The pass runs after every draw and at the start, and not behind a condition that cannot be true.
    for method, where in (("componentDidMount", "start"), ("componentDidUpdate", "every draw")):
        # The runtime above the board has methods of the same name: the board's own is the one that runs the pass.
        bodies = [body_after(code[m.start():], re.compile(r"^\s*" + method + r"\(\)\s*\{", re.M)) for m in re.finditer(r"^\s*" + method + r"\(\)\s*\{", code, re.M)]
        mb = next((x for x in bodies if x is not None and "nbPass" in x), None)
        if mb is None:
            problems.append("bundle: " + method + "() no longer runs the keyboard / words pass (" + where + ")")
            continue
        call = re.search(r"try\s*\{\s*this\.nbPass\(\);\s*\}\s*catch", mb)
        if call is None:
            problems.append("bundle: " + method + "() no longer runs the keyboard / words pass (" + where + ")")
        elif DEAD.search(mb[max(0, call.start() - 60): call.end()]) is not None:
            problems.append("bundle: the pass in " + method + "() sits behind a condition that can never be true")
    # The pass translates the board's words FIRST, then names things in that language.
    pb = body_after(code, re.compile(r"^\s*nbPass\(\)\s*\{", re.M))
    if pb is None:
        problems.append("bundle: no nbPass() found")
    elif pb.find("this.translateDom(root)") < 0 or pb.find("this.translateDom(root)") > pb.find("role', 'button'"):
        problems.append("bundle: nbPass() must translate the words before it names the controls")
    # Text only, in every method of these two edits: nothing here may make markup.
    for method in ("nbPass", "translateDom", "announce", "nbBind", "tr"):
        mb = body_after(code, re.compile(r"^\s*" + method + r"\([^)]*\)\s*\{", re.M))
        if mb is None:
            problems.append("bundle: no " + method + "() found")
        elif re.search(r"innerHTML|insertAdjacentHTML|document\.write|outerHTML", mb) is not None:
            problems.append("bundle: " + method + "() makes markup (the board's words and announcements are text only)")
    # The Tab keeper is installed on the window, in the capture phase, so no other handler can let focus out first.
    if "window.addEventListener('keydown', this._nbKey, true)" not in code:
        problems.append("bundle: the Tab / arrow-key handler is no longer installed on the window")
    # The Tab keeper's own conditions are live (a wrap switched off with `false &&` would let focus out of a dialog).
    tk = code.find("e.key === 'Tab'")
    if tk >= 0 and DEAD.search(code[tk:tk + 700]) is not None:
        problems.append("bundle: the Tab keeper in nbBind() has a condition that can never be true")
    # A toast is translated before it is shown.
    if re.search(r"flash\(msg\)\s*\{\s*msg\s*=\s*this\.tr\(msg\);", code) is None:
        problems.append("bundle: flash() no longer translates the message before it shows it")
    return problems


def b3_problems(code: str) -> list[str]:
    problems = []
    for what, needle in B3_NEEDLES:
        if needle not in code:
            problems.append("bundle: " + what + " (`" + needle + "` is gone)")
    # 39: a removal is offered an undo only through offerUndo(), called from the successful branch of remove().
    if re.search(r"if\s*\(res && res\.ok\)\s*\{\s*drop\(\);\s*this\.offerUndo\(p,\s*res\.revision\);", code) is None:
        problems.append("bundle: a successful removal no longer offers Undo with the version the removal left")
    # 44: a file or PDF the portal serves is counted by the portal (ics.php, pdf.php); a beacon on top counted every
    # download twice. The server-file branch of addToCalendar(), the calendar link's click and the PDF link's click
    # therefore carry no count call; only the browser-made fallback file does.
    ac = body_after(code, re.compile(r"^\s*addToCalendar\(sel\)\s*\{", re.M))
    if ac is None:
        problems.append("bundle: no addToCalendar(sel) method found")
    else:
        server = re.search(r"if\s*\(u\)\s*\{(.*?)return;\s*\}", ac, re.S)
        if server is None:
            problems.append("bundle: addToCalendar() no longer has a branch for the portal's own file")
        elif "count(" in server.group(1):
            problems.append("bundle: the portal's own calendar file is counted by a beacon as well as by the server (twice)")
        if ac.count(".count('ics'") != 1:
            problems.append("bundle: the browser-made calendar file must send exactly one 'ics' beacon")
    for handler in ("icsClick", "pdfClick"):
        hm = re.search(handler + r":\s*\(e\)\s*=>\s*\{([^}]*)\}", code)
        if hm is None:
            problems.append("bundle: no " + handler + " handler found")
        elif "count(" in hm.group(1):
            problems.append("bundle: " + handler + " sends a beacon for a file the portal counts itself (twice)")
    # 42: the host's count is only ever asked, never given anything about the person.
    for m in re.finditer(r"h\.count\(([^)]*)\)", code):
        if m.group(1).replace(" ", "") != "kind,id":
            problems.append("bundle: host.count is given more than the kind and the notice's number: " + m.group(0))
    return problems


def b2_problems(raw: str, code: str) -> list[str]:
    problems = []
    for what, needle in B2_NEEDLES:
        if needle not in code:
            problems.append("bundle: " + what + " (`" + needle + "` is gone)")
    # 28: every live window.open names both noopener and noreferrer.
    for m in re.finditer(r"window\.open\(", code):
        depth, i = 0, m.end() - 1
        while i < len(code):
            if code[i] == "(":
                depth += 1
            elif code[i] == ")":
                depth -= 1
                if depth == 0:
                    break
            i += 1
        call = code[m.start():i + 1]
        if "noopener" not in call or "noreferrer" not in call:
            problems.append("bundle: a window.open call lacks 'noopener,noreferrer': " + call[:70])
    for m in re.finditer(r"<a\b[^>]*target=\\?\"_blank\\?\"[^>]*>", code):
        if "noopener" not in m.group(0) or "noreferrer" not in m.group(0):
            problems.append("bundle: a target=_blank link lacks rel=\"noopener noreferrer\"")
    # 33: a card's video never starts by itself; the bobbing pill stops under reduced motion.
    if re.search(r"autoplay", code.split("data-play-mark")[0][-1500:], re.I) is not None:
        problems.append("bundle: the card's video autoplays again")
    if "'bobHint 1.6s ease-in-out infinite'" in code and "reduceMotion ? 'none'" not in code:
        problems.append("bundle: the hint pill bobs even under reduced motion")
    # 35: a notice's details are never put in as markup.
    if "dangerouslySetInnerHTML" in code and "details" in code[code.find("dangerouslySetInnerHTML") - 200:code.find("dangerouslySetInnerHTML") + 200]:
        problems.append("bundle: details are put in as HTML")
    return problems


def bundle_problems(text: str) -> list[str]:
    code = strip_comments(text)
    problems = []
    for method, call in (("shareUrl", "h.shareUrl("), ("shareNote", "h.shareNote(")):
        body = body_after(code, re.compile(r"^\s*" + method + r"\(\)\s*\{", re.M))
        if body is None:
            problems.append(f"bundle: no {method}() method found")
            continue
        at = body.find(call)
        if at < 0 or re.search(r"\bh\.%s\s*\(" % method, body) is None:
            problems.append(f"bundle: {method}() has no live call to {call}")
            continue
        if DEAD.search(body[: at + len(call)]) is not None:
            problems.append(f"bundle: the {call} call in {method}() sits behind a condition that can never be true")
        loc = body.find("location.href")
        if method == "shareUrl" and (loc < 0 or at > loc):
            problems.append("bundle: shareUrl() does not ask the host BEFORE its location.href fallback")
    # Hand-edit 17's two ends: the template prints {{ shareNote }} and the
    # page-properties object the template reads is given a live shareNote.
    # Without either, the answer from the host is computed and never shown.
    if "{{ shareNote }}" not in text:
        problems.append("bundle: the template no longer prints {{ shareNote }}")
    if re.search(r"(?m)^\s*(?:/\*.*?\*/\s*)?shareNote\s*:\s*this\.shareNote\(\)\s*,", text) is None:
        problems.append("bundle: the page properties no longer supply shareNote: this.shareNote()")
    # Hand-edit 22 (#1257): scheduleMeta() uses the server's words and next date
    # BEFORE its own date arithmetic. Lose it and a repeat or a run of days reads
    # as an empty date on the board, with nothing looking broken.
    sm = body_after(code, re.compile(r"^\s*scheduleMeta\(p\)\s*\{", re.M))
    if sm is None:
        problems.append("bundle: no scheduleMeta(p) method found")
    else:
        live = re.search(r"typeof\s+p\.whenLabel\s*===\s*'string'\s*&&\s*p\.whenLabel\s*!==\s*''\s*\)\s*\{[^}]*label:\s*p\.whenLabel", sm)
        if live is None:
            problems.append("bundle: scheduleMeta() no longer returns the server's whenLabel")
        else:
            if DEAD.search(sm[: live.end()]) is not None:
                problems.append("bundle: the whenLabel line in scheduleMeta() sits behind a condition that can never be true")
            if sm.find("new Date(p.date") >= 0 and sm.find("new Date(p.date") < live.start():
                problems.append("bundle: scheduleMeta() does its own date arithmetic BEFORE using the server's whenLabel")
    # Hand-edit 23: the form shows a repeat's summary and a link to the schedule page.
    for needle, what in (("data-schedule-summary", "the summary of a repeat"), ("{{ f_schedHref }}", "the Edit schedule link")):
        if needle not in text:
            problems.append("bundle: the form template no longer draws " + what)
    if re.search(r"f_schedHref\s*:\s*f\.schedHref", text) is None:
        problems.append("bundle: the form properties no longer supply f_schedHref")
    # Hand-edit 24 (#1257): cats() asks the host for the board's own categories
    # BEFORE it falls back to the usual nine. Lose it and every board offers the
    # nine words whatever its managers set up, with nothing looking broken.
    cb = body_after(code, re.compile(r"^\s*cats\(\)\s*\{", re.M))
    if cb is None:
        problems.append("bundle: no cats() method found")
    else:
        live = re.search(r"Array\.isArray\(\s*h\.categories\s*\)", cb)
        nine = cb.find("'Music'")
        if live is None or nine < 0 or live.start() > nine:
            problems.append("bundle: cats() no longer asks host.categories BEFORE the usual nine")
        elif DEAD.search(cb[: live.end() + 40]) is not None:
            problems.append("bundle: the host.categories line in cats() sits behind a condition that can never be true")
        elif re.search(r"return\s+ok\.slice\(\)", cb) is None:
            problems.append("bundle: cats() no longer returns the host's categories")
    # Hand-edit 25 (#1257): display() carries pinned/order and the list is sorted
    # pinned-first. Lose either and a pin does nothing on the board.
    if re.search(r"_pinned\s*:\s*p\.pinned\s*\?\s*1\s*:\s*0", code) is None:
        problems.append("bundle: display() no longer carries _pinned from the server's pinned")
    srt = re.search(r"visible\.sort\(([^;]*)\);", code)
    if srt is None or "_pinned" not in srt.group(1) or srt.group(1).find("_pinned") > srt.group(1).find("_sort"):
        problems.append("bundle: the list is no longer sorted pinned-first (before the date)")
    elif DEAD.search(srt.group(1)) is not None:
        problems.append("bundle: the pinned-first sort sits behind a condition that can never be true")
    # Hand-edits 26 and 27 (#1257, P6): the board's own colours. The helper re-checks every colour as
    # exactly #rrggbb; the wall, the chip and the template all use it; the usual colours stay the fallback.
    hc = re.search(r"\bhostColour\s*\(\s*key\s*,\s*usual\s*\)\s*\{([^\n]*)", code)
    if hc is None or "/^#[0-9a-f]{6}$/" not in hc.group(1) or "props.colours" not in hc.group(1):
        problems.append("bundle: hostColour() is missing or no longer re-checks the colour as #rrggbb")
    elif DEAD.search(hc.group(1)) is not None:
        problems.append("bundle: hostColour() sits behind a condition that can never be true")
    if re.search(r"const wallBg = this\.hostColour\('wall',\s*tones\[this\.props\.wallTone\] \|\| '#241c14'\)", code) is None:
        problems.append("bundle: the wall no longer takes the board's colour (with today's wall as the fallback)")
    for key, usual in (("heading", "#f1e7d4"), ("text", "#caa980"), ("accent", "#e8c98a"), ("accentOn", "#1c150c")):
        if re.search(r"this\.hostColour\('" + key + r"',\s*'" + usual + r"'\)", code) is None:
            problems.append(f"bundle: the {key} colour no longer comes from the board (usual {usual})")
    if "'background:' + accentColour + '; color:' + accentOn" not in code:
        problems.append("bundle: the chosen category chip no longer uses the board's accent")
    for want in ("color:{{ headColour }}", "color:{{ textColour }}", "color:{{ accentOn }}; background:{{ accentColour }}"):
        if want not in code:
            problems.append("bundle: the template no longer draws with " + want)
    problems += b2_problems(text, code)
    problems += b3_problems(code)
    problems += b5_problems(code, text)
    return problems


def page_problems(text: str) -> list[str]:
    # index.php mixes PHP, HTML and JavaScript: only whole-line // notes and
    # block comments are removed, which is exact for how this file is written.
    code = re.sub(r"/\*.*?\*/", "", text, flags=re.S)
    code = "\n".join(l for l in code.split("\n") if not l.lstrip().startswith("//"))
    problems = []
    if re.search(r"\bcategories\s*:\s*<\?php[^;]*\$boardCategories\b", code) is None or re.search(r"\$boardCategories\s*=\s*NoticeboardBoards::categoryNames\(", code) is None:
        problems.append("index.php: the page no longer gives the board its own categories (host.categories)")
    # Hand-edits 26 and 27 (#1257, P6): the page hands the board its colours, read through the one class.
    if re.search(r"\$boardColours\s*=\s*NoticeboardColours::propsFor\(", code) is None or re.search(r"'colours'\s*=>\s*\$boardColours\b", code) is None:
        problems.append("index.php: the page no longer gives the board its own colours (props.colours)")
    for prop in ("shareUrl", "shareNote", "scheduleUrl", "pdfUrl", "loadAll"):
        body = body_after(code, re.compile(r"\b" + prop + r"\s*:\s*function\s*\([^)]*\)\s*\{"))
        if body is None:
            problems.append(f"index.php: no live `{prop}: function` property")
            continue
        if DEAD.search(body) is not None:
            problems.append(f"index.php: {prop} is behind a condition that can never be true")
        returns = re.findall(r"\breturn\b\s*([^;]*);", body)
        real = [r for r in returns if r.strip() not in ("", "''", '""', "null", "undefined")]
        if real == []:
            problems.append(f"index.php: {prop} never returns anything")
    # B3 (#1257): the page hands the board its Undo, its counting and its calendar address, and marks a public QR.
    for prop in ("icsUrl", "restorePoster", "count"):
        body = body_after(code, re.compile(r"\b" + prop + r"\s*:\s*function\s*\([^)]*\)\s*\{"))
        if body is None:
            problems.append(f"index.php: no live `{prop}: function` property")
        elif DEAD.search(body) is not None:
            problems.append(f"index.php: {prop} is behind a condition that can never be true")
    # B5 (#1257): the page hands the board its words, made by the one class from the language files.
    if re.search(r"\bwords\s*:\s*<\?php[^;]*\$boardWords\b", code) is None or re.search(r"\$boardWords\s*=\s*NoticeboardWords::forLocale\(\s*I18n::locale\(\)", code) is None:
        problems.append("index.php: the page no longer gives the board its words (host.words from NoticeboardWords::forLocale)")
    for what, needle in (
        ("counting posts to the count address", "api/noticeboard/count"),
        ("the QR for a public notice carries ?via=qr", "via=qr"),
        ("Undo posts a restore", "restore: p.id"),
        ("a removal hands back the version it left", "res.data.revision"),
        ("the calendar address is the members' file", "noticeboard/ics"),
    ):
        if needle not in code:
            problems.append("index.php: " + what + " (`" + needle + "` is gone)")
    return problems


def self_test() -> int:
    good_b = open(BUNDLE, encoding="utf-8").read()
    good_p = open(PAGE, encoding="utf-8").read()
    cases = [("the real bundle", bundle_problems(good_b), False), ("the real page", page_problems(good_p), False)]
    call = "if (h && typeof h.shareUrl === 'function' && selId !== null && selId !== undefined) { try { const r = h.shareUrl(selId); if (r) return r; } catch(e) {} }"
    assert call in good_b, "self-test: the bundle's call line moved; update the plant"
    cases.append(("bundle: call commented out", bundle_problems(good_b.replace(call, "// " + call)), True))
    cases.append(("bundle: call under if (false)", bundle_problems(good_b.replace(call, "if (false) " + call)), True))
    cases.append(("bundle: call after location.href", bundle_problems(good_b.replace("const h = this.host(); const selId", "try { const u = new URL(location.href); } catch(e) {} const h = this.host(); const selId", 1)), True))
    nc = "if (h && typeof h.shareNote === 'function'"
    assert nc in good_b
    cases.append(("bundle: shareNote call removed", bundle_problems(good_b.replace("const r = h.shareNote(selId);", "const r = 'x';")), True))
    cases.append(("bundle: template placeholder removed", bundle_problems(good_b.replace("{{ shareNote }}", "x")), True))
    cases.append(("bundle: page property removed", bundle_problems(good_b.replace("shareNote: this.shareNote(),", "")), True))
    cases.append(("page: shareUrl property missing", page_problems(good_p.replace("shareUrl: function", "shareUrlGone: function")), True))
    cases.append(("page: shareUrl commented out", page_problems(re.sub(r"(?m)^(    shareUrl: function.*)$", r"//\1", good_p)), True))
    cases.append(("page: shareUrl returns nothing", page_problems(good_p.replace("return one ? one.url : '';", "return;")), True))
    cases.append(("page: shareUrl returns only an empty string", page_problems(good_p.replace("return one ? one.url : '';", "return '';")), True))
    cases.append(("page: shareUrl under if (false)", page_problems(good_p.replace("var one = window.NoticeboardHost.shares[id];\n      return one ? one.url", "var one = window.NoticeboardHost.shares[id];\n      if (false) { return one.url; }\n      return one ? one.url", 1).replace("return one ? one.url : '';", "return '';", 1)), True))
    wl = "if (typeof p.whenLabel === 'string' && p.whenLabel !== '')"
    assert wl in good_b, "self-test: the bundle's whenLabel line moved; update the plant"
    cases.append(("bundle: whenLabel line removed", bundle_problems(good_b.replace(wl, "if (false)")), True))
    cases.append(("bundle: whenLabel line behind && false", bundle_problems(good_b.replace(wl, "if (false && typeof p.whenLabel === 'string' && p.whenLabel !== '')")), True))
    cases.append(("bundle: summary removed from the form", bundle_problems(good_b.replace("data-schedule-summary", "data-gone")), True))
    cases.append(("bundle: link prop removed", bundle_problems(good_b.replace("f_schedHref: f.schedHref || ''", "f_schedHref: ''")), True))
    cases.append(("page: scheduleUrl missing", page_problems(good_p.replace("scheduleUrl: function", "scheduleUrlGone: function")), True))
    cases.append(("page: scheduleUrl returns nothing", page_problems(good_p.replace("return '<?php echo Router::urlForScript('noticeboard/schedule'); ?>?notice=' + m[1];", "return;")), True))
    cb = "const h = this.host(); if (h && Array.isArray(h.categories)) {"
    assert cb in good_b, "self-test: the bundle's cats() line moved; update the plant"
    cases.append(("bundle: cats() ignores host.categories", bundle_problems(good_b.replace(cb, "const h = this.host(); if (false) {")), True))
    cases.append(("bundle: cats() asks host AFTER the nine", bundle_problems(good_b.replace(cb, "if (Math.random() > 2) return ['Music']; const h = this.host(); if (h && Array.isArray(h.categories)) {")), True))
    cases.append(("bundle: cats() host line behind && false", bundle_problems(good_b.replace("Array.isArray(h.categories))", "Array.isArray(h.categories) && false)")), True))
    cases.append(("bundle: _pinned not carried", bundle_problems(good_b.replace("_pinned: p.pinned ? 1 : 0", "_pinned: 0")), True))
    cases.append(("bundle: sort no longer pinned-first", bundle_problems(good_b.replace("(b._pinned - a._pinned) || (a._pinned ? (a._order - b._order) : 0) || ", "")), True))
    cases.append(("bundle: pinned sort after the date", bundle_problems(good_b.replace("(b._pinned - a._pinned) || (a._pinned ? (a._order - b._order) : 0) || (a._sort - b._sort)", "(a._sort - b._sort) || (b._pinned - a._pinned)")), True))
    cases.append(("bundle: hostColour no longer re-checks", bundle_problems(good_b.replace("/^#[0-9a-f]{6}$/.test(v)", "typeof v === 'string'")), True))
    cases.append(("bundle: wall ignores the board's colour", bundle_problems(good_b.replace("this.hostColour('wall',", "this.hostColourOff('wall',")), True))
    cases.append(("bundle: heading colour hard-coded again", bundle_problems(good_b.replace("color:{{ headColour }}", "color:#f1e7d4")), True))
    cases.append(("bundle: Add button accent hard-coded again", bundle_problems(good_b.replace("color:{{ accentOn }}; background:{{ accentColour }}", "color:#1c150c; background:#e8c98a")), True))
    cases.append(("bundle: chip loses the accent", bundle_problems(good_b.replace("'background:' + accentColour + '; color:' + accentOn", "'background:#e8c98a; color:#1c150c")), True))
    cases.append(("bundle: usual accent changed", bundle_problems(good_b.replace("this.hostColour('accent', '#e8c98a')", "this.hostColour('accent', '#ff0000')")), True))
    cases.append(("page: colours not handed over", page_problems(good_p.replace("'colours' => $boardColours", "'coloursGone' => $boardColours")), True))
    cases.append(("page: categories property removed", page_problems(re.sub(r"(?m)^\s*categories: <\?php.*$", "", good_p)), True))
    for what, needle in B2_NEEDLES:
        cases.append(("bundle: " + what + " removed", bundle_problems(good_b.replace(needle, "XGONEX")), True))
    cases.append(("bundle: a window.open loses noopener", bundle_problems(good_b.replace("window.open(sel.image, '_blank', 'noopener,noreferrer')", "window.open(sel.image, '_blank')")), True))
    cases.append(("bundle: a new window.open without it", bundle_problems(good_b + "\nwindow.open('https://x.test', '_blank');\n"), True))
    cases.append(("bundle: the event link loses its rel", bundle_problems(good_b.replace('rel=\\"noopener noreferrer\\"', 'rel=\\"nofollow\\"')), True))
    for what, needle in B3_NEEDLES:
        cases.append(("bundle: " + what + " removed", bundle_problems(good_b.replace(needle, "XGONEX")), True))
    for what, needle in B5_NEEDLES:
        assert needle in good_b, "self-test: a B5 needle is not in the bundle: " + needle
        cases.append(("bundle: " + what + " removed", bundle_problems(good_b.replace(needle, "XGONEX")), True))
    cases.append(("bundle: the skip is switched off (const u = null)", bundle_problems(good_b.replace("const skip = (el) => { const u = el.closest('[data-nb-user]');", "const skip = (el) => { const u = null;")), True))
    cases.append(("bundle: the skip no longer lets chrome through changed", bundle_problems(good_b.replace("return !(c && u.contains(c)); };", "return false; };")), True))
    cases.append(("bundle: text nodes no longer skipped", bundle_problems(good_b.replace("|| skip(pe)) continue;", ") continue;")), True))
    cases.append(("bundle: labels no longer skipped", bundle_problems(good_b.replace("      if (skip(el)) return;\n      const own", "      const own")), True))
    cases.append(("bundle: own-name attribute no longer honoured", bundle_problems(good_b.replace("if (own.indexOf(' ' + a + ' ') >= 0) return; ", "")), True))
    cases.append(("bundle: opened notice's details unmarked", bundle_problems(good_b.replace("<div data-notice-details data-nb-user ", "<div data-notice-details ")), True))
    cases.append(("bundle: a title block unmarked", bundle_problems(good_b.replace("<div data-nb-user>{{ sel.location }}</div>", "<div>{{ sel.location }}</div>")), True))
    cases.append(("bundle: preview title unmarked", bundle_problems(re.sub(r"<div data-nb-user( [^>]*)>\{\{ pv\.title \}\}", r"<div\1>{{ pv.title }}", good_b, count=1)), True))
    cases.append(("bundle: board heading unmarked", bundle_problems(good_b.replace("<div data-nb-user style=\\\"font-family:'Bricolage Grotesque'", "<div style=\\\"font-family:'Bricolage Grotesque'")), True))
    cases.append(("bundle: the dialog's name is translated again", bundle_problems(good_b.replace(' data-nb-user-attrs=\\"aria-label\\" tabindex', ' tabindex')), True))
    cases.append(("bundle: category options unmarked", bundle_problems(good_b.replace("<option data-nb-user value=", "<option value=")), True))
    cases.append(("bundle: the pass no longer runs after a draw", bundle_problems(good_b.replace("/* WebMS hand-edit (#1257): 45, 46. After every draw: the board's words in the reader's language, then names, tab stops, focus and live announcements. */ try { this.nbPass(); } catch(e) {}", "")), True))
    cases.append(("bundle: the pass behind && false", bundle_problems(good_b.replace("try { this.nbPass(); } catch(e) {}\n  }\n\n  palette()", "if (false) try { this.nbPass(); } catch(e) {}\n  }\n\n  palette()")), True))
    cases.append(("bundle: the pass at the start removed", bundle_problems(good_b.replace("this.nbBind(); try { this.nbPass(); } catch(e) {}", "this.nbBind();")), True))
    cases.append(("bundle: words translated after naming", bundle_problems(good_b.replace("    this.translateDom(root);\n    root.classList.toggle", "    root.classList.toggle").replace("    // Said aloud: that a notice", "    this.translateDom(root);\n    // Said aloud: that a notice")), True))
    cases.append(("bundle: the words go in as markup", bundle_problems(good_b.replace("if (r !== t) n.nodeValue = r;", "if (r !== t) pe.innerHTML = r;")), True))
    cases.append(("bundle: an announcement goes in as markup", bundle_problems(good_b.replace("el.textContent = text; }, 60)", "el.innerHTML = text; }, 60)")), True))
    cases.append(("bundle: the key handler moves off the window", bundle_problems(good_b.replace("window.addEventListener('keydown', this._nbKey, true)", "document.addEventListener('keydown', this._nbKey, true)")), True))
    cases.append(("bundle: flash shows an untranslated message", bundle_problems(good_b.replace("flash(msg) { msg = this.tr(msg); this.announce(msg);", "flash(msg) { this.announce(msg);")), True))
    cases.append(("bundle: Tab is no longer kept inside (the wrap is switched off)", bundle_problems(good_b.replace("if (e.shiftKey && (!inside || a === f[0]))", "if (false && e.shiftKey && (!inside || a === f[0]))")), True))
    cases.append(("page: words not handed over", page_problems(good_p.replace("words: <?php", "wordsGone: <?php")), True))
    cases.append(("page: words not made by the one class", page_problems(good_p.replace("NoticeboardWords::forLocale(I18n::locale()", "[] + (I18n::locale()")), True))
    cases.append(("bundle: removal no longer offers undo", bundle_problems(good_b.replace("this.offerUndo(p, res.revision);", "")), True))
    cases.append(("bundle: server calendar file also beacons", bundle_problems(good_b.replace("if (u) { /* WebMS hand-edit (#1257): 44.", "if (u) { this.count('ics', sel.id); /* WebMS hand-edit (#1257): 44.")), True))
    cases.append(("bundle: calendar link click beacons again", bundle_problems(good_b.replace("icsClick: (e) => { e.stopPropagation();", "icsClick: (e) => { e.stopPropagation(); this.count('ics', sl.id);")), True))
    cases.append(("bundle: PDF link click beacons again", bundle_problems(good_b.replace("pdfClick: (e) => { e.stopPropagation();", "pdfClick: (e) => { e.stopPropagation(); this.count('ics', sl.id);")), True))
    cases.append(("bundle: browser-made file no longer beacons", bundle_problems(good_b.replace("URL.revokeObjectURL(o), 5000); this.count('ics', sel.id);", "URL.revokeObjectURL(o), 5000);")), True))
    cases.append(("bundle: host.count is given more", bundle_problems(good_b + "\nh.count(kind, id, navigator.userAgent);\n"), True))
    cases.append(("page: icsUrl missing", page_problems(good_p.replace("icsUrl: function", "icsUrlGone: function")), True))
    cases.append(("page: restorePoster missing", page_problems(good_p.replace("restorePoster: function", "restorePosterGone: function")), True))
    cases.append(("page: count missing", page_problems(good_p.replace("count: function", "countGone: function")), True))
    cases.append(("page: count address gone", page_problems(good_p.replace("api/noticeboard/count", "api/noticeboard/gone")), True))
    cases.append(("page: QR mark gone", page_problems(good_p.replace("via=qr", "via=x")), True))
    cases.append(("page: restore not posted", page_problems(good_p.replace("restore: p.id", "gone: p.id")), True))
    cases.append(("page: removal revision not handed back", page_problems(good_p.replace("res.data.revision", "res.data.gone")), True))
    cases.append(("page: members' calendar file gone", page_problems(good_p.replace("noticeboard/ics", "noticeboard/gone")), True))
    cases.append(("page: pdfUrl missing", page_problems(good_p.replace("pdfUrl: function", "pdfUrlGone: function")), True))
    cases.append(("page: loadAll missing", page_problems(good_p.replace("loadAll: function", "loadAllGone: function")), True))
    bad = 0
    for name, problems, should_fail in cases:
        ok = (len(problems) > 0) == should_fail
        print(("  ok   " if ok else "  FAIL ") + name + ("" if ok else "  -> " + repr(problems)))
        bad += 0 if ok else 1
    print(f"{len(cases) - bad} of {len(cases)} self-test cases behaved")
    return 1 if bad else 0


def main() -> int:
    if len(sys.argv) > 1 and sys.argv[1] == "--self-test":
        return self_test()
    problems = bundle_problems(open(BUNDLE, encoding="utf-8").read()) + page_problems(open(PAGE, encoding="utf-8").read())
    if problems:
        print("The noticeboard's share hooks are broken (#1257):")
        for p in problems:
            print("  - " + p)
        print("Without both halves the board quietly shares the signed-in members' address again.")
        return 1
    print("OK: the board script asks the host for a notice's share address, note, categories and pinned order, and the page supplies them.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
