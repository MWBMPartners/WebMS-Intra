#!/usr/bin/env python3
"""
The noticeboard's view counts hold nothing about WHO looked (#1257, B3, D-279).

Path: tools/audit-checks/check_noticeboard_counts_anonymous.py

    python3 tools/audit-checks/check_noticeboard_counts_anonymous.py              check web/
    python3 tools/audit-checks/check_noticeboard_counts_anonymous.py --self-test  plant faults; prove them caught

WHY THIS EXISTS
---------------
The owner agreed to count how often each notice is looked at on one condition: a daily total per notice and
nothing about the person (D-279). The table has no column for one (tools/noticeboard-counts-selftest.php reads
information_schema), but a column is only half of it: the code that fills it must not READ anything that
identifies a visitor either, or the next person to add "unique visitors" has the data in hand. This check fails
if the counting path reads the network address, the browser's name, the referrer or any other request header, a
cookie, a session id, `$_REQUEST`, `$_SESSION` or the environment.

WHAT IT COVERS
--------------
- WHOLE files that exist only to count: api/count.php and the NoticeboardCounts class.
- The COUNTING STATEMENTS of files that do other things too (the public door, the calendar file and the PDF):
  every statement that mentions NoticeboardCounts. The number of such statements per file is pinned, so a
  counting call added or removed fails the check until somebody has looked (fails BOTH WAYS).
It uses PHP's own tokeniser (a probe script beside this one), so a comment that says "we never read
REMOTE_ADDR" is not a fault and a real read spelled any way PHP spells it is.

WHAT IT CANNOT SEE (D-065: presence, not behaviour)
---------------------------------------------------
- A value read ELSEWHERE and passed in through a parameter (`bump()` takes only the organisation, the notice and
  the kind, and the whole-file check of the class pins that); a header name built by joining pieces of text.
- Whether the counts are right: tools/noticeboard-counts-selftest.php drives that.
Exit status: 0 clean, 1 a fault, 2 the check could not run (php missing): it says so and never passes quietly.
"""
from __future__ import annotations

import json
import os
import subprocess
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
PROBE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "noticeboard-counts-probe.php")

# (path under web/, mode, how many counting statements the file must hold; None = not counted for whole files)
FILES = (
    ("_apps/noticeboard/api/count.php", "whole", None),
    ("_core/NoticeboardCounts.php", "whole", None),
    ("_core/PublicDoor.php", "statements", 2),      # the calendar/PDF file, and the notice page (page view or scan)
    ("_apps/noticeboard/ics.php", "statements", 1),  # the one bump
    ("_apps/noticeboard/pdf.php", "statements", 1),
)


class CouldNotRun(Exception):
    pass


def probe(source: str, mode: str) -> dict:
    try:
        r = subprocess.run(["php", PROBE, mode], input=source, capture_output=True, text=True, timeout=60)
    except (OSError, subprocess.SubprocessError) as e:
        raise CouldNotRun("php could not be started: " + str(e))
    if r.returncode != 0:
        raise CouldNotRun("the probe failed: " + r.stderr.strip()[:200])
    return json.loads(r.stdout)


def problems_for(path: str, source: str, mode: str, want: int | None) -> list[str]:
    out = []
    r = probe(source, mode)
    for f in r["found"]:
        out.append(f"{path}:{f['line']}: the counting path reads {f['what']}, which can identify a visitor")
    if mode == "statements" and want is not None and r["mentions"] != want:
        out.append(f"{path}: {r['mentions']} mention(s) of NoticeboardCounts, expected {want}; a counting call was added or removed, so look at what it reads and update this list")
    if mode == "whole" and len(source.strip()) == 0:
        out.append(f"{path}: the file is empty")
    return out


def check(web: str) -> list[str]:
    out = []
    for rel, mode, want in FILES:
        p = os.path.join(web, rel)
        if not os.path.isfile(p):
            out.append(f"{rel}: the file is missing")
            continue
        out += problems_for(rel, open(p, encoding="utf-8").read(), mode, want)
    return out


def self_test() -> int:
    good = "<?php\nfunction f($db) { /* we never read REMOTE_ADDR */ // nor $_COOKIE\n return $db; }\n"
    plants = [
        ("REMOTE_ADDR read", "<?php $x = $_SERVER['REMOTE_ADDR'];", True),
        ("user agent read", "<?php $x = $_SERVER[\"HTTP_USER_AGENT\"];", True),
        ("referrer read", "<?php $x = $_SERVER['HTTP_REFERER'] ?? '';", True),
        ("any other header", "<?php $x = $_SERVER['HTTP_ACCEPT_LANGUAGE'];", True),
        ("cookie read", "<?php $x = $_COOKIE['a'];", True),
        ("session id", "<?php $x = session_id();", True),
        ("request array", "<?php $x = $_REQUEST['a'];", True),
        ("header function", "<?php $x = getallheaders();", True),
        ("address in an interpolated string", "<?php $x = \"{$_SERVER['REMOTE_ADDR']}\";", True),
        ("only a comment", good, False),
        ("a clean file", "<?php function bump($db, int $site, int $poster, string $kind): void { $db->query('x'); }", False),
    ]
    bad = 0
    for name, src, should in plants:
        got = len(problems_for("plant", src, "whole", None)) > 0
        ok = got == should
        print(("  ok   " if ok else "  FAIL ") + name)
        bad += 0 if ok else 1
    # statements mode: only the counting statement is judged, and the number is pinned
    shared = "<?php\n$a = $_SERVER['REMOTE_ADDR'];\nNoticeboardCounts::bump($db, 1, 2, 'page');\n"
    ok1 = problems_for("shared", shared, "statements", 1) == []
    shared2 = "<?php\nNoticeboardCounts::bump($db, 1, 2, $_SERVER['HTTP_USER_AGENT']);\n"
    ok2 = len(problems_for("shared", shared2, "statements", 1)) == 1
    ok3 = len(problems_for("shared", "<?php\n$a = 1;\n", "statements", 1)) == 1
    ok4 = len(problems_for("shared", shared + "NoticeboardCounts::bump($db, 1, 2, 'scan');\n", "statements", 1)) == 1
    for name, ok in (("a read outside the counting statement is left alone", ok1), ("a read inside it is caught", ok2),
                     ("a counting call removed is caught", ok3), ("a counting call added is caught", ok4)):
        print(("  ok   " if ok else "  FAIL ") + name)
        bad += 0 if ok else 1
    # the real tree is clean
    real = check(os.path.join(ROOT, "web"))
    ok5 = real == []
    print(("  ok   " if ok5 else "  FAIL ") + "the real files are clean" + ("" if ok5 else " -> " + repr(real)))
    bad += 0 if ok5 else 1
    total = len(plants) + 5
    print(f"{total - bad} of {total} self-test cases behaved")
    return 1 if bad else 0


def main() -> int:
    try:
        if len(sys.argv) > 1 and sys.argv[1] == "--self-test":
            return self_test()
        problems = check(os.path.join(ROOT, "web"))
    except CouldNotRun as e:
        print("check_noticeboard_counts_anonymous: COULD NOT RUN: " + str(e))
        return 2
    if problems:
        print("The noticeboard's view counts read something that can identify a visitor (D-279):")
        for p in problems:
            print("  - " + p)
        return 1
    print("check_noticeboard_counts_anonymous: OK - the counting path reads nothing about who looked.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
