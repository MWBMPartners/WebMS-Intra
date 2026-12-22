#!/usr/bin/env python3
# Path: tools/audit-checks/check_shared_flash.py
"""
The message a form leaves is printed by ONE box, and by nothing else. 💬

WHY THIS CHECK EXISTS (#1263, A11 and M22)
------------------------------------------
Handlers all over the portal answer a form by writing `$_SESSION['flash_msg']`
and sending the person back. `web/_core/templates/flash.php`, which header.php
runs, prints that message once, with a role a screen reader uses (status for
good news, alert for a refusal). Until December 2026 about a hundred and
seventy pages ALSO took the message out of the session themselves and drew it
with their own markup: no role, a different look on each page, and a page that
forgot to do it showed nothing at all. Every one of them is gone now. This
check keeps it so.

WHAT IT FAILS ON
----------------
  1. A page under web/_apps/ (or a template under web/_core/templates/) whose
     CODE takes `$_SESSION['flash_msg']` out of the session or reads it, and
     which is not named in check_shared_flash.exempt.txt.
  2. An entry on that list whose file does not do so any more (the list must not
     outlive its reasons), or whose file is not there.
  3. An entry of kind own-head that includes header.php (then it IS covered by
     the shared box and has no reason to print its own), or any entry (except
     "waiting") whose own box carries no role attribute.
  4. The shared box itself losing its role or its marker.

HOW IT READS A PAGE
-------------------
By asking PHP's own tokeniser (shared-flash-probe.php), never by searching the
text: nearly every page quotes the key in a comment explaining a fix, and a text
search finds the prose. A handler that WRITES a message (`=`, `.=`), or only
asks whether one is waiting (`isset`, `empty`), is not a reader. There is no
fallback if PHP cannot run: the check says so and fails.

WHAT IT CANNOT SEE
------------------
A message read through a variable key or another name for the session array;
and the sibling channels some pages keep (`rota_flash`, `notifications_flash`,
`email_template_flash`, `visitor_flash`), which are different keys with their
own pages and are not part of this rule.

Usage:  python3 tools/audit-checks/check_shared_flash.py [--self-test]
Exit:   0 clean; 1 a problem; 2 could not run.

@package   Portal\\Tools
@author    MWBM Partners Ltd (t/a MWservices)
@copyright 2026-present MWBM Partners Ltd (t/a MWservices)
@license   All Rights Reserved
"""

from __future__ import annotations

import os
import re
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
PROBE = os.path.join(HERE, "shared-flash-probe.php")
EXEMPT_FILE = os.path.join(HERE, "check_shared_flash.exempt.txt")
KINDS = ("own-head", "own-message", "marker", "waiting")
SCAN_DIRS = ("web/_apps", "web/_core/templates")
SHARED_BOX = "web/_core/templates/flash.php"
# The shared box is the one place allowed to take the message out by design.
SKIP_FILES = (SHARED_BOX,)


class CouldNotRun(Exception):
    """PHP or the probe is not available: there is no second-best reading."""


def repo_root() -> str:
    return os.path.dirname(os.path.dirname(HERE))


def php_files(root: str) -> list[str]:
    found: list[str] = []
    for top in SCAN_DIRS:
        for base, _dirs, names in os.walk(os.path.join(root, top)):
            for name in names:
                if name.endswith(".php") is True:
                    rel = os.path.relpath(os.path.join(base, name), root).replace(os.sep, "/")
                    if rel not in SKIP_FILES:
                        found.append(rel)
    return sorted(found)


def readers(root: str, files: list[str]) -> set[str]:
    php = shutil.which("php")
    if php is None or os.path.isfile(PROBE) is False:
        raise CouldNotRun("PHP is not on PATH, or shared-flash-probe.php is missing")
    out: set[str] = set()
    # In chunks, so a very long file list never exceeds the command line.
    for i in range(0, len(files), 200):
        chunk = [os.path.join(root, f) for f in files[i:i + 200]]
        done = subprocess.run([php, PROBE, *chunk], capture_output=True, text=True,
                              stdin=subprocess.DEVNULL, timeout=120)
        if done.returncode != 0:
            raise CouldNotRun("the probe exited " + str(done.returncode) + ": " + done.stderr[:200])
        for line in done.stdout.splitlines():
            path, _, answer = line.partition("\t")
            rel = os.path.relpath(path, root).replace(os.sep, "/")
            if answer == "broken":
                raise CouldNotRun(rel + " does not parse")
            if answer == "reads":
                out.add(rel)
    return out


def read_exempt(path: str) -> tuple[dict[str, tuple[str, str]], list[str]]:
    entries: dict[str, tuple[str, str]] = {}
    problems: list[str] = []
    with open(path, encoding="utf-8") as handle:
        for number, raw in enumerate(handle, 1):
            line = raw.strip()
            if line == "" or line.startswith("#") is True:
                continue
            parts = [p.strip() for p in line.split(" | ", 2)]
            if len(parts) != 3 or parts[1] not in KINDS or parts[2] == "":
                problems.append(f"{os.path.basename(path)} line {number}: write `<file> | <kind> | <why>` "
                                f"with a kind from {', '.join(KINDS)} and words that explain it.")
                continue
            if parts[0] in entries:
                problems.append(f"{os.path.basename(path)} line {number}: {parts[0]} is listed twice.")
            entries[parts[0]] = (parts[1], parts[2])
    return entries, problems


def has_role_on_alert(text: str) -> bool:
    """The page's own box carries a role: an `alert alert-` box with one within reach, or any alert/status role.

    This is deliberately loose (a page also has other alerts), so it says the
    role is PRESENT somewhere in a box; it cannot tell which box is the message.
    """
    spots = [m.start() for m in re.finditer(r"alert alert-", text)]
    if any("role=" in text[s:s + 420] for s in spots) is True:
        return True
    return re.search(r"role=\"(alert|status|<\?php)", text) is not None


def run(root: str) -> tuple[list[str], int]:
    problems: list[str] = []
    box = os.path.join(root, SHARED_BOX)
    if os.path.isfile(box) is False:
        problems.append(f"{SHARED_BOX} is not there: the one box every page relies on has gone.")
    else:
        text = open(box, encoding="utf-8").read()
        if "data-portal-flash" not in text or "role=" not in text:
            problems.append(f"{SHARED_BOX} no longer marks its box (data-portal-flash) or gives it a role.")

    entries, list_problems = read_exempt(EXEMPT_FILE_OVERRIDE or EXEMPT_FILE)
    problems += list_problems
    found = readers(root, php_files(root))

    for rel in sorted(found - set(entries)):
        problems.append(
            f"{rel} takes the saved message out of the session itself. Delete its read, its unset and its own box: "
            f"header.php already prints it once, with a role. If the page truly needs its own spot, add it to "
            f"check_shared_flash.exempt.txt with a reason, and give the box a role.")
    for rel, (kind, _why) in sorted(entries.items()):
        path = os.path.join(root, rel)
        if os.path.isfile(path) is False:
            problems.append(f"{rel} is on the exempt list and the file is not there. Remove the line.")
            continue
        if rel not in found:
            problems.append(f"{rel} is on the exempt list but no longer reads the message itself. "
                            f"The entry has stopped being true: remove the line.")
            continue
        text = open(path, encoding="utf-8").read()
        if kind == "own-head" and re.search(r"templates['\"\s.,DIRECTORY_SEPARATOR]*header\.php", text) is not None:
            problems.append(f"{rel} is listed own-head but includes header.php, which already prints the message. "
                            f"Convert it, or change the kind.")
        if kind != "waiting" and has_role_on_alert(text) is False:
            problems.append(f"{rel} keeps its own message box but none carries a role. Add "
                            f"role=\"alert\" (a refusal) or role=\"status\" (good news).")
    return problems, len(found)


EXEMPT_FILE_OVERRIDE: str | None = None


def self_test() -> int:
    global EXEMPT_FILE_OVERRIDE
    failures = 0

    def case(name: str, files: dict[str, str], exempt: str, want_red: bool, needle: str = "") -> None:
        nonlocal failures
        global EXEMPT_FILE_OVERRIDE
        with tempfile.TemporaryDirectory() as tmp:
            for rel, body in files.items():
                target = os.path.join(tmp, rel)
                os.makedirs(os.path.dirname(target), exist_ok=True)
                with open(target, "w", encoding="utf-8") as handle:
                    handle.write(body)
            ex = os.path.join(tmp, "exempt.txt")
            with open(ex, "w", encoding="utf-8") as handle:
                handle.write(exempt)
            EXEMPT_FILE_OVERRIDE = ex
            problems, _n = run(tmp)
        red = problems != []
        ok = red is want_red and (needle == "" or any(needle in p for p in problems))
        print(("  ok  " if ok else "  BAD ") + name + ("" if ok else f"  -> {problems}"))
        if ok is False:
            failures += 1

    box = {SHARED_BOX: "<?php echo '<div data-portal-flash role=\"status\">';"}
    page = "web/_apps/x/page.php"
    reader = ("<?php\n$m = (string) ($_SESSION['flash_msg'] ?? '');\nunset($_SESSION['flash_msg']);\n"
              "?><div class=\"alert alert-info\" role=\"status\"><?php echo $m; ?></div>")

    case("clean tree is green", {**box, page: "<?php $_SESSION['flash_msg'] = 'Saved.'; $_SESSION['flash_msg'] .= ' More.';"}, "", False)
    case("a quote in a comment is not a reader", {**box, page: "<?php\n// unset($_SESSION['flash_msg']) used to be here\n/* $_SESSION['flash_msg'] ?? '' */\n"}, "", False)
    case("isset and empty only ask", {**box, page: "<?php if (isset($_SESSION['flash_msg']) === false && empty($_SESSION['flash_msg']) === true) { $x = 1; }"}, "", False)
    case("a list written to is a handler", {**box, page: "<?php [$_SESSION['flash_msg'], $_SESSION['flash_type']] = f();"}, "", False)
    case("PLANT: a page prints its own copy", {**box, page: reader}, "", True, "takes the saved message")
    case("PLANT: unset alone is a reader", {**box, page: "<?php unset($_SESSION['flash_msg'], $_SESSION['flash_type']);"}, "", True, "takes the saved message")
    case("PLANT: a stale entry fails", {**box, page: "<?php $a = 1;"}, f"{page} | own-message | gone\n", True, "stopped being true")
    case("PLANT: an entry for a missing file fails", {**box}, f"{page} | own-message | gone\n", True, "not there")
    case("listed with a role is green", {**box, page: reader}, f"{page} | own-message | needs its own\n", False)
    case("PLANT: listed without a role fails", {**box, page: reader.replace(' role="status"', "")}, f"{page} | own-message | x\n", True, "carries a role")
    case("waiting needs no role", {**box, page: reader.replace(' role="status"', "")}, f"{page} | waiting | other work\n", False)
    case("PLANT: own-head that includes header.php fails",
         {**box, page: reader + "<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';"},
         f"{page} | own-head | x\n", True, "includes header.php")
    case("a bad list line fails", {**box, page: "<?php $a = 1;"}, "nonsense\n", True, "write `<file>")
    case("PLANT: the shared box losing its role fails", {SHARED_BOX: "<?php echo '<div>';", page: "<?php $a = 1;"}, "", True, "no longer marks")

    EXEMPT_FILE_OVERRIDE = None
    print(("self-test: all cases behaved" if failures == 0 else f"self-test: {failures} case(s) wrong"))
    return 0 if failures == 0 else 1


def main() -> int:
    if "--self-test" in sys.argv[1:]:
        try:
            return self_test()
        except CouldNotRun as why:
            print("COULD NOT RUN: " + str(why))
            return 2
    try:
        problems, count = run(repo_root())
    except CouldNotRun as why:
        print("COULD NOT RUN: " + str(why) + ". There is no fallback; a skipped check reads like a passing one.")
        return 2
    if problems != []:
        print("FAIL: the shared message box is not the only one.")
        for line in problems:
            print("  - " + line)
        return 1
    print(f"OK: only the {count} pages on the exempt list take the saved message out of the session themselves; "
          f"every other page leaves it to the shared box.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
