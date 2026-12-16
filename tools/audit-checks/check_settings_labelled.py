#!/usr/bin/env python3
"""
Every seeded setting has a plain-English name, and every name has its setting.

WHY THIS EXISTS
---------------
The Settings page shows a church administrator the names and descriptions in
web/_core/data/settings-labels.php. A setting added without a line there falls
back to its raw key ("ai_assist.userDailyCap"), which is the complaint the file
was written to end; a line left behind after its setting is removed is a
description of nothing. So this fails BOTH ways.

HOW
---
The keys a fresh installation ends up holding are read from full_schema.sql:
INSERTs into tblSettings add them, and DELETEs that name keys literally remove
them, in file order. Comments are blanked first. The labels are read by asking
PHP to load the file, because part of it is built by loops and a text reading
of PHP would be a guess.

WHAT IT CANNOT SEE: whether a description is TRUE; a key removed by LIKE or a
subquery; a key inserted by a statement built at run time.

Exit code: 0 when clean, 1 on a finding or when PHP cannot be run.
"""
from __future__ import annotations

import json
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCHEMA = ROOT / "web" / "_sql" / "full_schema.sql"
LABELS = ROOT / "web" / "_core" / "data" / "settings-labels.php"

# Settings the portal creates itself when they are first needed. They are not
# seeded but do appear on the Settings page, so they are labelled. Each must
# still be named somewhere in the portal's code, or the entry has gone stale.
CREATED_AT_RUN_TIME = {
    "giving.retention.taxReceipts",
    "portal.schema_newest",
    "webhooks.anyPort",
}

TOKEN = re.compile(
    r"""
    (?P<comment>--(?=\s|$)[^\n]*|\#[^\n]*|/\*.*?\*/)
  | (?P<string>'(?:[^'\\]|\\.|'')*')
  | (?P<ident>`[^`]*`)
  | (?P<word>[A-Za-z_@][A-Za-z0-9_@$]*)
  | (?P<punct>[(),;=])
  | (?P<other>[^\s])
    """,
    re.S | re.X,
)


def statements(sql: str):
    current: list[tuple[str, str]] = []
    for m in TOKEN.finditer(sql):
        kind = m.lastgroup
        if kind == "comment":
            continue
        text = m.group()
        if kind == "punct" and text == ";":
            if current:
                yield current
            current = []
        else:
            current.append((kind, text))
    if current:
        yield current


def seeded_keys() -> set[str]:
    present: set[str] = set()
    for toks in statements(SCHEMA.read_text(encoding="utf-8")):
        head = [t.strip("`").lower() for _, t in toks[:5]]
        if "tblsettings" not in head:
            continue
        strings = [t[1:-1] for k, t in toks if k == "string"]
        if head[0] == "delete":
            present -= set(strings)
        elif head[0] == "insert":
            at = head.index("tblsettings") + 1
            if at >= len(toks) or toks[at][1] != "(":
                continue
            columns = []
            i = at + 1
            while toks[i][1] != ")":
                if toks[i][1] != ",":
                    columns.append(toks[i][1].strip("`").lower())
                i += 1
            if "settingkey" not in columns:
                continue
            pos = columns.index("settingkey")
            rest = toks[i + 1:]
            if rest and rest[0][1].lower() == "values":
                depth, field = 0, 0
                for kind, text in rest[1:]:
                    if kind == "word" and depth == 0:
                        break  # ON DUPLICATE KEY UPDATE, or AS new
                    if text == "(":
                        depth += 1
                        if depth == 1:
                            field = 0
                    elif text == ")":
                        depth -= 1
                    elif text == "," and depth == 1:
                        field += 1
                    elif kind == "string" and depth == 1 and field == pos:
                        present.add(text[1:-1])
            else:
                # INSERT ... SELECT: the key is the literal in the key's place.
                field, depth = 0, 0
                for kind, text in rest:
                    low = text.lower()
                    if low == "select" or (kind == "word" and low == "distinct"):
                        continue
                    if kind == "word" and low == "from" and depth == 0:
                        break
                    if text == "(":
                        depth += 1
                    elif text == ")":
                        depth -= 1
                    elif text == "," and depth == 0:
                        field += 1
                    elif kind == "string" and depth == 0 and field == pos:
                        present.add(text[1:-1])
    return present


def main() -> int:
    seeded = seeded_keys()
    if len(seeded) < 300:
        print(f"FAIL: only {len(seeded)} seeded settings were read from full_schema.sql, "
              "which means this check has stopped understanding the file.")
        return 1
    try:
        out = subprocess.run(
            ["php", "-r", "echo json_encode(require $argv[1]);", str(LABELS)],
            capture_output=True, text=True, check=True,
        ).stdout
        data = json.loads(out)
    except (OSError, subprocess.CalledProcessError, ValueError) as exc:
        print(f"FAIL: could not load {LABELS.name} with PHP ({type(exc).__name__}). "
              "This check needs `php` on the PATH and the file to parse.")
        return 1

    labels, groups = data["settings"], data["groups"]
    problems: list[str] = []
    for key in sorted(seeded - set(labels)):
        problems.append(f"'{key}' is seeded but has no plain-English name in {LABELS.name}")
    for key in sorted(set(labels) - seeded - CREATED_AT_RUN_TIME):
        problems.append(f"'{key}' has a name in {LABELS.name} but is no longer seeded")
    code = ""
    for path in (ROOT / "web" / "_core").rglob("*.php"):
        if path != LABELS:
            code += path.read_text(encoding="utf-8", errors="replace")
    for key in sorted(CREATED_AT_RUN_TIME):
        if key in seeded:
            problems.append(f"'{key}' is seeded now: take it off CREATED_AT_RUN_TIME in this check")
        elif key not in code:
            problems.append(f"'{key}' is on CREATED_AT_RUN_TIME but no longer named in web/_core")
    for prefix in sorted({k.split(".", 1)[0] for k in seeded} - set(groups)):
        problems.append(f"the group '{prefix}' has no plain-English heading in {LABELS.name}")
    for prefix in sorted(set(groups) - {k.split(".", 1)[0] for k in seeded}):
        problems.append(f"the group '{prefix}' has a heading in {LABELS.name} but no seeded settings")
    for table in (labels, groups):
        for key, entry in table.items():
            if len(entry) != 2 or not all(isinstance(v, str) and v.strip() for v in entry):
                problems.append(f"'{key}' needs both a name and a description")

    if problems:
        print(f"FAIL: {len(problems)} problem(s) with the settings' plain-English names:")
        for p in problems:
            print(f"  - {p}")
        return 1
    print(f"OK: all {len(seeded)} seeded settings have a plain-English name and description.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
