#!/usr/bin/env python3
"""
Only SecretSettings reads the encryption key file (#582 item 3) — hard gate.

Path: tools/audit-checks/check_one_key_reader.py

    python3 -I tools/audit-checks/check_one_key_reader.py              run the check
    python3 -I tools/audit-checks/check_one_key_reader.py --self-test  run its planted faults

WHAT IT GUARDS
--------------
The key file used to be read in FOUR places that had to agree (bootstrap.php,
SecretSettings, AssetRegister's salt, AddressFingerprint). Once the key can be
CHANGED, a reader that knows only the current file would silently stop
matching: bootstrap's own copy could not open a value sealed with a retired
key, and a salt read separately would not move with the rest. So now
`Portal\\Core\\SecretSettings` is the ONE reader (keyFileContents(), the key
ring, retiredKeys()), and everything else asks it.

THE RULE (presence only, D-065)
-------------------------------
Under web/, outside SecretSettings.php and the installer (which runs before
the portal and cannot load it), no code (comments removed) may
  (a) hold the WHOLE string 'enc.key', 'enc.key.new' or 'retired-keys.json', or
  (b) assemble a path of the form `_auth_keys` / `enc.key` in one string, or
  (c) use one of the constants SecretSettings::KEY_FILE, NEW_KEY_FILE or
      RETIRED_FILE in a statement that also calls a function that reads a file.
KeyRotation uses only the constants and writes (the writer check covers it); a
constant in an error message is not a read and is allowed.
The exception list FAILS BOTH WAYS.

WHAT IT CANNOT SEE: a name assembled from pieces, a path passed in from another
file, or a read through a variable that an earlier statement set from the
constant (one hop is NOT followed here: a write is the dangerous direction and
the writer check follows it).
"""
from __future__ import annotations

import pathlib
import re
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import key_check_common as kc  # noqa: E402

WHOLE = re.compile(r"""(['"])(?:enc\.key(?:\.new)?|retired-keys\.json)\1""")
PATHLIKE = re.compile(r"""_auth_keys['"]?\s*(?:\.\s*DIRECTORY_SEPARATOR\s*\.\s*['"]|[/\\])enc\.key""")
CONST = re.compile(r"SecretSettings::(?:KEY_FILE|NEW_KEY_FILE|RETIRED_FILE)\b|\bself::(?:KEY_FILE|NEW_KEY_FILE|RETIRED_FILE)\b")
READ_FN = re.compile(
    r"\b(file_get_contents|fopen|is_file|is_readable|file_exists|file|readfile|filesize|copy|fread|stream_get_contents|installReadFile)\s*\(",
    re.I,
)

# KeyRotation names the files only through the constants (it checks for a
# leftover new file and reads the retired file's raw entries to rewrite them).
# It is exempt from rule (c) alone, and must still trip it (stale otherwise).
CONST_READERS = {
    "web/_core/KeyRotation.php": "the one class that changes the key reads its own files",
}

ALLOWED = {
    "web/_core/SecretSettings.php": "the one reader of the key file",
    "web/_install/index.php": "the installer runs before the portal and cannot load SecretSettings",
}


def mask_strings(st: str) -> str:
    """Empty every quoted string, so a word inside a message is not taken for a call."""
    single = r"'(?:[^'\\]|\\.)*'"
    double = r'"(?:[^"\\]|\\.)*"'
    return re.sub(single + "|" + double, "''", st)


def findings(path: str, text: str, rule_c: bool = True) -> list[str]:
    code = kc.php_code(text)
    out: list[str] = []
    for st in kc.statements(code):
        short = " ".join(st.split())[:100]
        if WHOLE.search(st) is not None or PATHLIKE.search(st) is not None:
            out.append(f"{path}: {short}")
        elif rule_c is True and CONST.search(st) is not None and READ_FN.search(mask_strings(st)) is not None:
            out.append(f"{path}: {short}")
    return out


def run() -> int:
    bad: list[str] = []
    seen = {k: 0 for k in ALLOWED}
    seen_c = {k: 0 for k in CONST_READERS}
    for p in kc.php_files():
        r = kc.rel(p)
        text = p.read_text(encoding="utf-8", errors="replace")
        if r in CONST_READERS:
            bad.extend(findings(r, text, rule_c=False))
            seen_c[r] = len(findings(r, text, rule_c=True))
            continue
        f = findings(r, text)
        if r in ALLOWED:
            seen[r] = len(f)
        else:
            bad.extend(f)
    for r, n in seen_c.items():
        if n == 0:
            bad.append(f"{r}: listed in CONST_READERS ({CONST_READERS[r]}) but no longer reads through the constants — remove it")
    for r, n in seen.items():
        if n == 0:
            bad.append(f"{r}: listed as a key reader ({ALLOWED[r]}) but no longer names the key file — remove it from ALLOWED")
    if bad:
        print("FAIL — the key file may be read only by SecretSettings (and the installer):")
        for line in bad:
            print("  " + line)
        return 1
    print(f"OK — only {', '.join(sorted(ALLOWED))} name the key file.")
    return 0


def self_test() -> int:
    cases = [
        ("the old bootstrap path", "<?php $k = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . 'enc.key';", 1),
        ("a whole literal", "<?php $n = 'enc.key';", 1),
        ("double quotes", '<?php $n = "retired-keys.json";', 1),
        ("a slash path", "<?php $k = '/_auth_keys/enc.key';", 1),
        ("a constant read", "<?php $c = file_get_contents($d . SecretSettings::KEY_FILE);", 1),
        ("a constant read on a masked string", "<?php $m = 'file(' . SecretSettings::KEY_FILE;", 0),
        ("a constant in a message", "<?php throw new \\RuntimeException('missing ' . SecretSettings::KEY_FILE);", 0),
        ("prose naming the file", "<?php $m = 'Put the original enc.key back (in the _auth_keys folder).';", 0),
        ("comment only", "<?php // 'enc.key'\n$x = 1;", 0),
        ("inline html", "<code>enc.key</code><?php $x = 1; ?>", 0),
    ]
    failed = 0
    for label, src, want in cases:
        got = len(findings("x.php", src))
        if got != want:
            print(f"  self-test FAILED: {label} (wanted {want}, got {got})")
            failed += 1
    for r in CONST_READERS:
        if (kc.ROOT / r).exists() is False or len(findings(r, (kc.ROOT / r).read_text(encoding="utf-8"))) == 0:
            print(f"  self-test FAILED: {r} no longer reads through the constants")
            failed += 1
    for r in ALLOWED:
        if (kc.ROOT / r).exists() is False or len(findings(r, (kc.ROOT / r).read_text(encoding="utf-8"))) == 0:
            print(f"  self-test FAILED: {r} no longer names the key file")
            failed += 1
    if failed == 0:
        print(f"self-test OK — {len(cases)} planted cases and the exception list behave.")
        return 0
    return 1


if __name__ == "__main__":
    sys.exit(self_test() if "--self-test" in sys.argv else run())
