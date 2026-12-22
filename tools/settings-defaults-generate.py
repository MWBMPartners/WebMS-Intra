#!/usr/bin/env python3
"""Writes web/_core/data/settings-defaults.php: the value each setting SHIPS with.

WHY THIS EXISTS (A19, #1263)
----------------------------
The Advanced settings page shows, beside a setting an administrator has
changed, the value it shipped with, and lets a global administrator put it
back. Until now that shipped value was written down in ONE place only: the
seed statements in web/_sql/full_schema.sql. A PHP page cannot read an SQL
file at run time (shared hosting, no command line, and the file is not part of
what a web request should open), so the values are copied out ONCE, here, into
a data file the page can load. tools/audit-checks/check_settings_defaults_current.py
fails when the file and the install script disagree, in either direction.

WHAT IS LEFT OUT, ON PURPOSE
----------------------------
* A secret. A seed that marks a row sensitive is skipped, and so is any key whose
  NAME looks like one (its last part: token, secret, password, key, ...): the page must never show a
  stored secret, and a shipped value for one is no use to anybody. The name test
  is a second fence behind the mark, not a replacement for it.
* A per-organisation seed (a row with a siteID). The page compares with what the
  INSTALLATION ships.
* A seed whose value names an outside company (a web address, or a key in
  HOSTS_NAMED_KEYS): see the note by that list.
* A seed whose value is not a plain text or number (a function call, a SELECT).
  Such a key has no shipped value on record and the page says nothing about it.

HOW IT READS THE SCRIPT
-----------------------
It reuses the statement reader of check_settings_labelled.py (comments blanked,
quoted text kept whole). INSERTs add keys and DELETEs remove them, in file
order, exactly as that check does (#675: a seed a later DELETE removes is NOT
seeded). The FIRST insert of a key wins, because every seed here is
`ON DUPLICATE KEY UPDATE settingKey = settingKey` or updates only defaultValue;
a seed whose ON DUPLICATE KEY UPDATE names settingValue makes the LAST win. An
UPDATE of tblSettings anywhere in the script stops this tool with an error: it
would change a shipped value in a way this reader does not follow, and a
person should extend it rather than have it guess.

USAGE
  python3 tools/settings-defaults-generate.py          write the file
  python3 tools/settings-defaults-generate.py --print  print it, write nothing

WHAT IT CANNOT SEE: a key inserted by a statement built at run time, or an
INSERT ... SELECT (no literal value to copy). Both are simply absent.

Exit code: 0 on success, 1 on any problem.
"""
from __future__ import annotations

import importlib.util
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parent
OUT = ROOT / "web" / "_core" / "data" / "settings-defaults.php"

_spec = importlib.util.spec_from_file_location(
    "labelled", ROOT / "tools" / "audit-checks" / "check_settings_labelled.py"
)
labelled = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(labelled)

# A name that looks like a secret is never written out, whatever its seed says.
# Only the LAST part of the name is tested: "auth.password.minLength" is a policy
# number, "mail.smtp.password" is a secret.
SECRET_NAME = re.compile(
    r"(token|secret|passphrase|api_?key|private_?key|credential|password$|key$|pem$|dsn$)",
    re.I,
)

# Left out too: a shipped value that NAMES an outside company. A web address (anything
# with "://") and the listed keys below. tools/audit-checks/check_outside_hosts_named.py
# counts every place under web/ that writes such a name, file by file, and a data file
# listing them would need a line there for each; the settings concerned are put
# back by hand (their shipped value is in the install script).
HOSTS_NAMED_KEYS = {"push.endpointHostAllowlist"}

_ESCAPES = {"n": "\n", "r": "\r", "t": "\t", "0": "\0", "\\": "\\", "'": "'", '"': '"'}


def unquote(text: str) -> str:
    """The text a MySQL single-quoted literal stands for."""
    body = text[1:-1].replace("''", "'")
    out, i = [], 0
    while i < len(body):
        ch = body[i]
        if ch == "\\" and i + 1 < len(body):
            nxt = body[i + 1]
            out.append(_ESCAPES.get(nxt, "\\" + nxt))
            i += 2
            continue
        out.append(ch)
        i += 1
    return "".join(out)


def field_value(tokens):
    """('text', value) | ('null', None) | ('number', '12') | ('other', None)."""
    if len(tokens) == 1 and tokens[0][0] == "string":
        return ("text", unquote(tokens[0][1]))
    if len(tokens) == 1 and tokens[0][1].lower() == "null":
        return ("null", None)
    if tokens and all(k == "other" and (t.isdigit() or t in ".-") for k, t in tokens):
        return ("number", "".join(t for _, t in tokens))
    return ("other", None)


def split_rows(rest):
    """Yield (fields, tail_tokens) for each VALUES (...) tuple; tail after the last tuple."""
    rows, depth, fields, cur = [], 0, [], []
    tail = []
    done = False
    for kind, text in rest:
        if done:
            tail.append((kind, text))
            continue
        if depth == 0:
            if text == "(":
                depth, fields, cur = 1, [], []
            elif kind == "word":
                done = True
                tail.append((kind, text))
            continue
        if text == "(":
            depth += 1
            cur.append((kind, text))
        elif text == ")":
            depth -= 1
            if depth == 0:
                fields.append(cur)
                rows.append(fields)
            else:
                cur.append((kind, text))
        elif text == "," and depth == 1:
            fields.append(cur)
            cur = []
        else:
            cur.append((kind, text))
    return rows, tail


def shipped() -> dict[str, str]:
    """key -> shipped value, for every plain, non-secret installation seed."""
    present: dict[str, str | None] = {}
    for toks in labelled.statements(labelled.SCHEMA.read_text(encoding="utf-8")):
        head = [t.strip("`").lower() for _, t in toks[:5]]
        if "tblsettings" not in head:
            continue
        if head[0] == "update":
            raise SystemExit(
                "STOP: full_schema.sql UPDATEs tblSettings. This reader does not follow "
                "an UPDATE of a shipped value; extend tools/settings-defaults-generate.py."
            )
        strings = [t[1:-1] for k, t in toks if k == "string"]
        if head[0] == "delete":
            for key in strings:
                present.pop(key, None)
            continue
        if head[0] != "insert":
            continue
        at = head.index("tblsettings") + 1
        if at >= len(toks) or toks[at][1] != "(":
            continue
        columns, i = [], at + 1
        while toks[i][1] != ")":
            if toks[i][1] != ",":
                columns.append(toks[i][1].strip("`").lower())
            i += 1
        if "settingkey" not in columns:
            continue
        rest = toks[i + 1:]
        if not rest or rest[0][1].lower() != "values":
            # INSERT ... SELECT: no literal value to copy. The key is not written out.
            continue
        rows, tail = split_rows(rest[1:])
        later_wins = any(t.strip("`").lower() == "settingvalue" for _, t in tail)
        for fields in rows:
            if len(fields) != len(columns):
                continue
            cell = {c: field_value(f) for c, f in zip(columns, fields)}
            kind, key = cell["settingkey"]
            if kind != "text":
                continue
            site = cell.get("siteid", ("null", None))
            if site[0] != "null":
                continue  # a per-organisation seed
            if key in present and later_wins is False:
                continue  # the first insert wins
            vkind, value = cell.get("settingvalue", ("null", None))
            sens = cell.get("issensitive", ("number", "0"))
            if vkind == "other" or sens[0] != "number" or sens[1] != "0":
                present[key] = None  # unknown or secret: remembered so a later seed cannot replace it
                continue
            if vkind == "text" and ("://" in value or key in HOSTS_NAMED_KEYS):
                present[key] = None
                continue
            present[key] = "" if vkind == "null" else str(value)
    return {
        k: v for k, v in sorted(present.items())
        if v is not None and SECRET_NAME.search(k.rsplit(".", 1)[-1]) is None
    }


def php_text(value: str) -> str:
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"


def render(values: dict[str, str]) -> str:
    lines = [
        "<?php",
        "// Path: web/_core/data/settings-defaults.php",
        "/**",
        " * GENERATED FILE. Do not edit by hand.",
        " *",
        " * The value each setting ships with on a fresh installation, copied out of the",
        " * seed statements in web/_sql/full_schema.sql by",
        " * tools/settings-defaults-generate.py (A19, #1263). The Advanced settings page",
        " * reads it to show a \"Changed\" mark and to put a value back.",
        " *",
        " * Secrets are NOT here (a seed marked sensitive, or a name that looks like one),",
        " * and neither is any setting whose seed is not a plain value.",
        " * tools/audit-checks/check_settings_defaults_current.py fails when this file and",
        " * the install script disagree, in either direction. To refresh it after a seed",
        " * changes:  python3 tools/settings-defaults-generate.py",
        " *",
        " * @package   Portal\\Core",
        " * @author    MWBM Partners Ltd (t/a MWservices)",
        " * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)",
        " * @license   All Rights Reserved",
        " */",
        "",
        "declare(strict_types=1);",
        "",
        "return [",
    ]
    for key, value in values.items():
        lines.append(f"    {php_text(key)} => {php_text(value)},")
    lines += ["];", ""]
    return "\n".join(lines)


def main() -> int:
    values = shipped()
    if len(values) < 300:
        print(f"FAIL: only {len(values)} shipped values were read: the reader has stopped working")
        return 1
    text = render(values)
    if "--print" in sys.argv:
        sys.stdout.write(text)
        return 0
    OUT.write_text(text, encoding="utf-8")
    print(f"Wrote {OUT.relative_to(ROOT)}: {len(values)} shipped values.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
