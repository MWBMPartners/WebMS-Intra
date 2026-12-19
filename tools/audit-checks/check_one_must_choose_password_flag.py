#!/usr/bin/env python3
"""
One place sets and clears the "choose a new password" mark (#582 item 2).

Path: tools/audit-checks/check_one_must_choose_password_flag.py

WHY THIS EXISTS
---------------
`tblLocalAccounts.mustChangePasswordAt` holds a person back from signing in on
their old password. If any page could set it (a person locked out for no
reason) or clear it (a mark that vanishes while an administrator believes
everybody was asked) the rule would mean two things. So exactly this much of
`web/_core/Auth.php` may write the column:

  * `requireNewPasswordFromEveryone()`  -> `SET mustChangePasswordAt = UTC_TIMESTAMP()`
  * `clearMustChoosePassword()`         -> `SET mustChangePasswordAt = NULL`

WHAT IT CHECKS (comments are blanked first, string literals kept, because the
SQL lives in strings)
  1. No file under `web/` other than `Auth.php` and the SQL files in
     `web/_sql/` names the column in code at all (the page reads counts through
     `Auth::newPasswordCounts()`).
  2. `Auth.php` holds exactly ONE statement setting the column to a moment and
     exactly ONE setting it to NULL; nothing else writes it.
  3. It fails BOTH ways: when the writers are gone it says so, rather than
     passing on an empty field.
  4. `storeHash()` still calls `clearMustChoosePassword(` (the clearing on a new
     password is the other half of the rule).

WHAT IT CANNOT SEE: a column name built by joining pieces, and a write made by
a statement with no SQL verb of its own. `--self-test` plants each fault.

Exit 0 = fine, 1 = a problem (or a failed self-test).
"""
from __future__ import annotations

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
WEB = ROOT / "web"
AUTH = WEB / "_core" / "Auth.php"
COLUMN = "mustChangePasswordAt"


def blank_comments(src: str) -> str:
    """Replace comments with spaces of the same length, stepping over string literals."""
    out, i, n = [], 0, len(src)
    while i < n:
        c = src[i]
        two = src[i:i + 2]
        if c in "'\"":
            q, j = c, i + 1
            while j < n and src[j] != q:
                j += 2 if src[j] == "\\" else 1
            out.append(src[i:j + 1])
            i = j + 1
        elif two == "//" or c == "#":
            if c == "#" and two == "#[":
                out.append(c)
                i += 1
                continue
            j = src.find("\n", i)
            j = n if j < 0 else j
            out.append(" " * (j - i))
            i = j
        elif two == "/*":
            j = src.find("*/", i + 2)
            j = n if j < 0 else j + 2
            out.append(re.sub(r"[^\n]", " ", src[i:j]))
            i = j
        else:
            out.append(c)
            i += 1
    return "".join(out)


def problems_in(auth_code: str, others: dict[str, str]) -> list[str]:
    found: list[str] = []
    for name, code in others.items():
        if COLUMN in code:
            found.append(f"{name}: names {COLUMN} in code; only Auth.php may")
    sets = re.findall(r"SET\s+`?" + COLUMN + r"`?\s*=\s*([A-Za-z_()]+)", auth_code)
    moments = [s for s in sets if s.upper().startswith("UTC_TIMESTAMP")]
    nulls = [s for s in sets if s.upper() == "NULL"]
    if len(sets) != 2 or len(moments) != 1 or len(nulls) != 1:
        found.append(
            f"Auth.php: expected exactly one SET {COLUMN} = UTC_TIMESTAMP() and one = NULL; saw {sets!r}"
        )
    m = re.search(r"function\s+storeHash\b(.*?)\n    }\n", auth_code, re.S)
    if m is None or "clearMustChoosePassword(" not in m.group(1):
        found.append("Auth.php: storeHash() no longer calls clearMustChoosePassword()")
    return found


def load() -> tuple[str, dict[str, str]]:
    auth = blank_comments(AUTH.read_text(encoding="utf-8"))
    others: dict[str, str] = {}
    for p in WEB.rglob("*.php"):
        if p == AUTH:
            continue
        others[str(p.relative_to(ROOT))] = blank_comments(p.read_text(encoding="utf-8", errors="replace"))
    return auth, others


def self_test() -> int:
    auth, others = load()
    bad = 0

    def expect(label: str, a: str, o: dict[str, str], want: bool) -> None:
        nonlocal bad
        got = bool(problems_in(a, o))
        if got != want:
            bad += 1
            print(f"SELF-TEST FAILED: {label} (reported={got}, wanted={want})")

    expect("real tree is clean", auth, others, False)
    expect("a page naming the column", auth, {**others, "web/_apps/x.php": f"<?php $q = 'UPDATE t SET {COLUMN} = NULL';"}, True)
    expect("a third setter", auth + f" 'UPDATE t SET `{COLUMN}` = NULL'", others, True)
    expect("setter removed", auth.replace("UTC_TIMESTAMP() '", "X '", 1).replace("= UTC_TIMESTAMP()", "= NOW()"), others, True)
    expect("storeHash no longer clears", auth.replace("self::clearMustChoosePassword($db, $existing)", ""), others, True)
    expect("a comment naming the column is fine", auth, {**others, "web/_apps/y.php": blank_comments(f"<?php // {COLUMN}\n")}, False)
    print("self-test: " + ("FAILED" if bad else "all planted faults caught"))
    return 1 if bad else 0


def main() -> int:
    if "--self-test" in sys.argv:
        return self_test()
    auth, others = load()
    found = problems_in(auth, others)
    for line in found:
        print("FAIL:", line)
    if found:
        return 1
    print(f"OK: {COLUMN} is written only by the two statements in Auth.php, and storeHash() clears it.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
