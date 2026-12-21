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
    return problems


def page_problems(text: str) -> list[str]:
    # index.php mixes PHP, HTML and JavaScript: only whole-line // notes and
    # block comments are removed, which is exact for how this file is written.
    code = re.sub(r"/\*.*?\*/", "", text, flags=re.S)
    code = "\n".join(l for l in code.split("\n") if not l.lstrip().startswith("//"))
    problems = []
    for prop in ("shareUrl", "shareNote", "scheduleUrl"):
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
    print("OK: the board script asks the host for a notice's share address and note, and the page supplies both.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
