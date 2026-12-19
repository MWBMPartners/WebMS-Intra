"""
Shared helpers for the three encryption-key checks (#582 item 3): one reader of
the code with PHP's comments and inline HTML taken out and string contents kept.

Path: tools/audit-checks/key_check_common.py

Not itself a check (no `check_` prefix, so the pre-push hook and the workflow
list do not run it). check_one_key_writer.py and check_one_key_reader.py import
it; keeping ONE copy of the scanner is the point, because three hand-written
comment strippers drift (the lesson of the audit checks' own history).

WHAT IT DOES: walks PHP source once, character by character. Outside
`<?php ... ?>` everything is dropped (inline HTML mentions file names in prose).
Inside, `//`, `#` (but not the attribute opener `#[`) and block comments are
dropped; single- and double-quoted strings are KEPT, because the names this
guard looks for are INSIDE strings. A `?>` inside a `//` comment ends PHP mode,
exactly as PHP does.

WHAT IT CANNOT SEE: heredoc/nowdoc bodies are treated as ordinary text, so a
quote inside one can confuse the string tracking after it. None of the files
that matter here holds one at a name it looks for.
"""
from __future__ import annotations

import pathlib
import re

ROOT = pathlib.Path(__file__).resolve().parents[2]
WEB = ROOT / "web"


def php_code(text: str) -> str:
    out: list[str] = []
    i, n = 0, len(text)
    in_php = False
    while i < n:
        if not in_php:
            j = text.find("<?", i)
            if j == -1:
                break
            if text.startswith("<?php", j):
                i = j + 5
            elif text.startswith("<?=", j):
                i = j + 3
                out.append(" echo ")
            else:
                i = j + 2
            in_php = True
            continue
        c = text[i]
        if c == "?" and text.startswith("?>", i):
            in_php = False
            out.append(";")
            i += 2
            continue
        if c in "'\"":
            q = c
            k = i + 1
            while k < n:
                if text[k] == "\\":
                    k += 2
                    continue
                if text[k] == q:
                    break
                k += 1
            out.append(text[i : k + 1])
            i = k + 1
            continue
        if c == "/" and text.startswith("//", i) or (c == "#" and not text.startswith("#[", i)):
            k = i
            while k < n and text[k] != "\n":
                if text.startswith("?>", k):
                    break
                k += 1
            i = k
            continue
        if c == "/" and text.startswith("/*", i):
            k = text.find("*/", i + 2)
            i = n if k == -1 else k + 2
            out.append(" ")
            continue
        out.append(c)
        i += 1
    return "".join(out)


def statements(code: str) -> list[str]:
    """Split comment-free code at `;`, `{` and `}` outside strings."""
    parts: list[str] = []
    cur: list[str] = []
    i, n = 0, len(code)
    while i < n:
        c = code[i]
        if c in "'\"":
            k = i + 1
            while k < n:
                if code[k] == "\\":
                    k += 2
                    continue
                if code[k] == c:
                    break
                k += 1
            cur.append(code[i : k + 1])
            i = k + 1
            continue
        if c in ";{}":
            parts.append("".join(cur))
            cur = []
        else:
            cur.append(c)
        i += 1
    parts.append("".join(cur))
    return [p.strip() for p in parts if p.strip() != ""]


def php_files() -> list[pathlib.Path]:
    return sorted(p for p in WEB.rglob("*.php") if p.is_file())


def rel(path: pathlib.Path) -> str:
    return path.relative_to(ROOT).as_posix()
