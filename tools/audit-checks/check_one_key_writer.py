#!/usr/bin/env python3
"""
Only KeyRotation (and the installer) write the encryption key files (#582 item 3) — hard gate.

Path: tools/audit-checks/check_one_key_writer.py

    python3 -I tools/audit-checks/check_one_key_writer.py              run the check
    python3 -I tools/audit-checks/check_one_key_writer.py --self-test  run its planted faults

WHAT IT GUARDS
--------------
`Portal\\Core\\KeyRotation` is the ONE class that writes `_auth_keys/enc.key`,
`enc.key.new` and `retired-keys.json`; it writes them in a careful order (the
old key on disk twice before the new one is swapped in, every close checked).
A second writer anywhere would be a way to lose the key, and with it every
stored secret, with nothing noticing. The installer writes the very first
key itself because it runs before any of this exists.

THE RULE (presence only, D-065: it reads code, it cannot run it)
----------------------------------------------------------------
Under web/, outside the exception list below, no PHP statement may both call a
function that writes or removes a file (file_put_contents, fopen, fwrite,
rename, unlink, copy, touch, chmod, tempnam, move_uploaded_file, symlink)
AND name a key file — the literal name (`enc.key`, `enc.key.new`,
`retired-keys.json`), one of the constants (KEY_FILE, NEW_KEY_FILE,
RETIRED_FILE, INSTALL_ENC_KEY_FILE), or a variable that an EARLIER statement in
the same file assigned from one of those (one hop).

The exception list FAILS BOTH WAYS: a listed file that no longer holds such a
statement is reported, because a stale exception reads as a guarantee.

WHAT IT CANNOT SEE, said plainly: a path built from pieces with no name in any
single statement (`$d . '/enc' . '.key'`), a path handed in as a function
parameter from another file, two hops through variables, and a write through
a function it has not heard of. It also cannot tell WHAT is written. Those need
a person reading the diff; this stops the plain, obvious second writer.
"""
from __future__ import annotations

import pathlib
import re
import sys

# -I removes the script's own folder from the import path; add that one folder back.
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import key_check_common as kc  # noqa: E402

WRITE_FN = re.compile(
    r"\b(file_put_contents|fopen|fwrite|fputs|rename|unlink|copy|touch|chmod|tempnam|move_uploaded_file|symlink|ftruncate|installWriteFile)\s*\(",
    re.I,
)
NAME = re.compile(
    r"enc\.key|retired-keys|\b(?:KEY_FILE|NEW_KEY_FILE|RETIRED_FILE|INSTALL_ENC_KEY_FILE)\b"
)
ASSIGN = re.compile(r"(\$\w+)\s*=(?!=)")

# file (relative to the repository) -> why it may write a key file.
ALLOWED = {
    "web/_core/KeyRotation.php": "the one class that changes the key",
    "web/_install/index.php": "the installer writes the very first key, before the portal exists",
}


def findings(path: str, text: str) -> list[str]:
    """One line per offending statement in this file's code."""
    code = kc.php_code(text)
    tainted: set[str] = set()
    out: list[str] = []
    for st in kc.statements(code):
        names_key = NAME.search(st) is not None
        m = ASSIGN.match(st.lstrip())
        if m is not None and names_key:
            tainted.add(m.group(1))
        uses_tainted = any(re.search(re.escape(v) + r"\b", st) for v in tainted)
        if WRITE_FN.search(st) is not None and (names_key or uses_tainted):
            out.append(f"{path}: {' '.join(st.split())[:110]}")
    return out


def run() -> int:
    bad: list[str] = []
    seen_allowed: dict[str, int] = {k: 0 for k in ALLOWED}
    for p in kc.php_files():
        r = kc.rel(p)
        f = findings(r, p.read_text(encoding="utf-8", errors="replace"))
        if r in ALLOWED:
            seen_allowed[r] = len(f)
        else:
            bad.extend(f)
    for r, n in seen_allowed.items():
        if n == 0:
            bad.append(f"{r}: listed as a key writer ({ALLOWED[r]}) but no longer writes one — remove it from ALLOWED")
    if bad:
        print("FAIL — the encryption key files may be written only by KeyRotation and the installer:")
        for line in bad:
            print("  " + line)
        return 1
    print(f"OK — only {', '.join(sorted(ALLOWED))} write a key file.")
    return 0


def self_test() -> int:
    cases = [
        ("direct write of the literal", "<?php file_put_contents($d . '/enc.key', $x);", 1),
        ("write through the constant", "<?php @unlink(SecretSettings::NEW_KEY_FILE);", 1),
        ("one hop through a variable", "<?php $p = $dir . SecretSettings::RETIRED_FILE;\nrename($tmp, $p);", 1),
        ("installer constant", "<?php fopen(INSTALL_ENC_KEY_FILE, 'wb');", 1),
        ("a read is fine", "<?php $c = file_get_contents($d . '/enc.key');", 0),
        ("name only in a comment", "<?php // we rename enc.key here\n$x = 1;", 0),
        ("name only in a block comment", "<?php /* unlink('enc.key'); */ $x = 1;", 0),
        ("name only in inline HTML", "<p>unlink enc.key</p><?php $x = 1; ?>", 0),
        ("an unrelated write", "<?php file_put_contents($log, 'enc.key was read');", 1),  # names it in a string: reported on purpose
        ("an unrelated write, no name", "<?php file_put_contents($log, 'hello');", 0),
        ("a ?> inside a // comment ends PHP", "<?php // ends ?> unlink('enc.key');\n", 0),
    ]
    failed = 0
    for label, src, want in cases:
        got = len(findings("x.php", src))
        if got != want:
            print(f"  self-test FAILED: {label} (wanted {want}, got {got})")
            failed += 1
    # The both-ways rule: ALLOWED entries must exist and write.
    real = {r: len(findings(r, (kc.ROOT / r).read_text(encoding="utf-8"))) for r in ALLOWED if (kc.ROOT / r).exists()}
    for r in ALLOWED:
        if r not in real or real[r] == 0:
            print(f"  self-test FAILED: {r} does not hold a key-writing statement")
            failed += 1
    if failed == 0:
        print(f"self-test OK — {len(cases)} planted cases and the exception list behave.")
        return 0
    return 1


if __name__ == "__main__":
    sys.exit(self_test() if "--self-test" in sys.argv else run())
