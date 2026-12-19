#!/usr/bin/env python3
"""
Every column sealed with the encryption key is in KeyRotation::SEALED_COLUMNS (#582 item 3) — hard gate.

Path: tools/audit-checks/check_sealed_columns_listed.py

    python3 -I tools/audit-checks/check_sealed_columns_listed.py              run the check
    python3 -I tools/audit-checks/check_sealed_columns_listed.py --self-test  run its planted faults

WHAT IT GUARDS
--------------
Changing the key re-seals every stored value that the old key sealed, from the
list in `KeyRotation::SEALED_COLUMNS`. A sealed column missing from that list
would be left under the OLD key: still readable while the retired key is kept,
and then silently unreadable the day somebody deletes it — which is the very
step that completes a response to a leaked key.

THE RULE (presence only, D-065)
-------------------------------
A column of `web/_sql/full_schema.sql` whose COMMENT says it holds a sealed
value (the words encrypt_setting, encrypted, sealed, scrambled, ciphertext or
SecretSettings, unless the comment says "not encrypted") must be named in
SEALED_COLUMNS or NOT_RESEALED, and the reverse: every name in those two lists
must be a real column, and — for SEALED_COLUMNS — either carry such a comment or
be one of SPECIAL (a column that is sealed only on some rows and so cannot say
so in its own comment).
The comments are read from CREATE TABLE and from `ALTER TABLE ... MODIFY COLUMN`.
A comment that is a TRUE exception (it says "encrypt" about something that is
not a stored sealed value) goes in NOT_A_SEALED_VALUE with its reason; that list
fails both ways too.

WHAT IT CANNOT SEE: a sealed column whose comment never says so (the fix is to
give it a comment, which is also why migration 491 comments tblZoomAccount), a
value sealed only inside another structure (a JSON blob, a session), and whether
the list's `where` text really selects the sealed rows.
"""
from __future__ import annotations

import pathlib
import re
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import key_check_common as kc  # noqa: E402

SCHEMA = kc.WEB / "_sql" / "full_schema.sql"
ROTATION = kc.WEB / "_core" / "KeyRotation.php"

SAYS_SEALED = re.compile(r"encrypt_setting|encrypted|sealed|scrambled|ciphertext|SecretSettings", re.I)
SAYS_NOT = re.compile(r"\bnot\s+encrypted|\bnever\s+encrypted", re.I)

# A column that is sealed only on some rows: the comment of its own cannot say so.
SPECIAL = {
    ("tblSettings", "settingValue"): "sealed only where isSensitive = 1",
}

# Comments that mention sealing about something else.
NOT_A_SEALED_VALUE: dict[tuple[str, str], str] = {
    ("tblAnonymousCheckinDays", "uniqueSenders"): "its comment says 'scrambled' about the addresses it was counted from; the column is a whole number",
    ("tblSettings", "isSensitive"): "the flag that says a setting's VALUE is sealed; the column itself is 0 or 1",
}

MARK = re.compile(r"CREATE TABLE IF NOT EXISTS `(\w+)`|ALTER TABLE `(\w+)`")
COLUMN = re.compile(r"`(\w+)`\s+[A-Za-z]+[^`;]*?COMMENT\s+'((?:\\.|[^'\\]|'')*)'", re.S)


def schema_columns(sql: str) -> tuple[set[tuple[str, str]], set[tuple[str, str]]]:
    """(columns that say they are sealed, every column seen)."""
    marks = [(m.start(), m.group(1) or m.group(2)) for m in MARK.finditer(sql)]
    sealed: set[tuple[str, str]] = set()
    seen: set[tuple[str, str]] = set()
    for i, (pos, table) in enumerate(marks):
        end = marks[i + 1][0] if i + 1 < len(marks) else len(sql)
        block = sql[pos:end]
        for m in re.finditer(r"^\s*(?:MODIFY COLUMN\s+)?`(\w+)`\s+[A-Za-z]", block, re.M):
            seen.add((table, m.group(1)))
        for m in COLUMN.finditer(block):
            col, comment = m.group(1), m.group(2)
            if SAYS_SEALED.search(comment) is not None and SAYS_NOT.search(comment) is None:
                sealed.add((table, col))
    return sealed, seen


def listed_columns(php: str) -> tuple[set[tuple[str, str]], set[tuple[str, str]]]:
    def block(name: str) -> str:
        m = re.search(r"const " + name + r" = \[(.*?)\n    \];", php, re.S)
        return m.group(1) if m else ""

    sealed: set[tuple[str, str]] = set()
    for m in re.finditer(r"'(tbl\w+)'\s*=>\s*\[\s*'pk'\s*=>\s*'\w+',\s*'columns'\s*=>\s*\[([^\]]*)\]", block("SEALED_COLUMNS")):
        for c in re.findall(r"'(\w+)'", m.group(2)):
            sealed.add((m.group(1), c))
    kept: set[tuple[str, str]] = set()
    for m in re.finditer(r"'(tbl\w+)'\s*=>\s*\[([^\]]*)\]", block("NOT_RESEALED")):
        for c in re.findall(r"'(\w+)'", m.group(2)):
            kept.add((m.group(1), c))
    return sealed, kept


def judge(sql: str, php: str, special: dict = SPECIAL, exceptions: dict = NOT_A_SEALED_VALUE) -> list[str]:
    says, seen = schema_columns(sql)
    listed, kept = listed_columns(php)
    bad: list[str] = []
    if not listed:
        bad.append("KeyRotation::SEALED_COLUMNS could not be read (or is empty)")
    for col in sorted(says - listed - kept - set(exceptions)):
        bad.append(f"{col[0]}.{col[1]} says it holds a sealed value but is not in KeyRotation::SEALED_COLUMNS")
    for col in sorted(listed):
        if col not in seen:
            bad.append(f"{col[0]}.{col[1]} is in SEALED_COLUMNS but is not a column in full_schema.sql")
        elif col not in says and col not in special:
            bad.append(f"{col[0]}.{col[1]} is in SEALED_COLUMNS but its comment does not say it is sealed (add one, or list it in SPECIAL)")
    for col in sorted(kept):
        if col not in seen:
            bad.append(f"{col[0]}.{col[1]} is in NOT_RESEALED but is not a column in full_schema.sql")
    for col in sorted(set(SPECIAL) | set(exceptions)):
        both = col in special
        if both and col not in listed:
            bad.append(f"SPECIAL names {col[0]}.{col[1]} but it is not in SEALED_COLUMNS — remove it")
        if col in exceptions and col not in says:
            bad.append(f"NOT_A_SEALED_VALUE names {col[0]}.{col[1]} but its comment no longer says it is sealed — remove it")
    return bad


def run() -> int:
    bad = judge(SCHEMA.read_text(encoding="utf-8"), ROTATION.read_text(encoding="utf-8"))
    if bad:
        print("FAIL — the sealed columns and KeyRotation::SEALED_COLUMNS disagree:")
        for b in bad:
            print("  " + b)
        return 1
    says, _ = schema_columns(SCHEMA.read_text(encoding="utf-8"))
    print(f"OK — {len(says)} columns say they are sealed, every one is in KeyRotation::SEALED_COLUMNS, and the reverse.")
    return 0


PHP_OK = """
    public const SEALED_COLUMNS = [
        'tblA' => ['pk' => 'id', 'columns' => ['secretCol'], 'where' => '', 'batch' => 5],
        'tblSettings' => ['pk' => 'settingID', 'columns' => ['settingValue'], 'where' => '', 'batch' => 5],
    ];
    public const NOT_RESEALED = [
        'tblHeld' => ['rowJson'],
    ];
"""
SQL_OK = """
CREATE TABLE IF NOT EXISTS `tblA` (
    `id` INT NOT NULL,
    `secretCol` TEXT DEFAULT NULL
        COMMENT 'Sealed with the key',
    `subject` VARCHAR(5) COMMENT 'Not encrypted: it is public'
);
CREATE TABLE IF NOT EXISTS `tblSettings` (
    `settingValue` MEDIUMTEXT
);
CREATE TABLE IF NOT EXISTS `tblHeld` (
    `rowJson` JSON
);
"""


def self_test() -> int:
    cases = [
        ("baseline is clean", SQL_OK, PHP_OK, 0),
        ("a sealed column missing from the list", SQL_OK.replace("`subject` VARCHAR(5) COMMENT 'Not encrypted: it is public'", "`other` TEXT COMMENT 'Encrypted token'"), PHP_OK, 1),
        ("a listed column that does not exist", SQL_OK, PHP_OK.replace("'secretCol'", "'gone'"), 3),
        ("a listed column whose comment says nothing", SQL_OK.replace("Sealed with the key", "A value"), PHP_OK, 1),
        ("'not encrypted' is not a sealed column", SQL_OK, PHP_OK, 0),
        ("an ALTER comment counts", SQL_OK + "ALTER TABLE `tblA`\n    MODIFY COLUMN `late` TEXT DEFAULT NULL COMMENT 'Sealed with the key';", PHP_OK, 1),
        ("an empty list is refused", SQL_OK, "", 3),
        ("a not-resealed column that is not a column", SQL_OK, PHP_OK.replace("'rowJson'", "'nope'"), 1),
    ]
    failed = 0
    for label, sql, php, want in cases:
        got = len(judge(sql, php, {('tblSettings', 'settingValue'): 'x'}, {}))
        if (want == 0 and got != 0) or (want > 0 and got == 0):
            print(f"  self-test FAILED: {label} (wanted {'clean' if want == 0 else 'a finding'}, got {got})")
            failed += 1
    if failed == 0:
        print(f"self-test OK — {len(cases)} planted cases behave.")
        return 0
    return 1


if __name__ == "__main__":
    sys.exit(self_test() if "--self-test" in sys.argv else run())
