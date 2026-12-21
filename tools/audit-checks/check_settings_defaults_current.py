#!/usr/bin/env python3
"""web/_core/data/settings-defaults.php says what web/_sql/full_schema.sql seeds.

The Advanced settings page shows the value a setting SHIPPED with, and a global
administrator can put it back (A19, #1263). The shipped values are copied out of
the install script by tools/settings-defaults-generate.py. A copy goes stale
silently, and a stale one would put back a value nobody ships any more, so this
fails BOTH ways:

  * a seeded setting that the data file lacks, or holds with another value;
  * a key in the data file that the install script does not (or no longer) seeds;
  * a secret: any name ending like one, or a seed marked sensitive, in the file;
  * the file's text differing from what the generator would write now.

It asks the generator itself (imported, so there is no second copy of the
reading rules) and asks PHP to load the data file, so what is compared is what
the page will really see.

WHAT IT CANNOT SEE: whether a shipped value is a GOOD one to put back, or a seed
the generator does not understand (those are left out of both sides).

Exit code: 0 when current, 1 on a finding or when PHP cannot be run.
"""
from __future__ import annotations

import importlib.util
import json
import shutil
import subprocess
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
DATA = ROOT / "web" / "_core" / "data" / "settings-defaults.php"


def load_generator():
    spec = importlib.util.spec_from_file_location("gen", ROOT / "tools" / "settings-defaults-generate.py")
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def findings(want: dict, have: dict, text: str, rendered: str) -> list[str]:
    problems = []
    for key in sorted(set(want) - set(have)):
        problems.append(f"{key} is seeded but is missing from settings-defaults.php")
    for key in sorted(set(have) - set(want)):
        problems.append(f"{key} is in settings-defaults.php but is not seeded (any more)")
    for key in sorted(set(want) & set(have)):
        if want[key] != have[key]:
            problems.append(f"{key} ships with a different value than settings-defaults.php holds")
    if not problems and text != rendered:
        problems.append("settings-defaults.php has the right values but is not the file the generator writes")
    return problems


def main() -> int:
    php = shutil.which("php")
    if php is None:
        print("FAIL: php is needed to read the settings defaults and is not on the PATH")
        return 1
    gen = load_generator()
    want = gen.shipped()
    if len(want) < 300:
        print(f"FAIL: only {len(want)} shipped values were read: the reader has stopped working")
        return 1
    if not DATA.is_file():
        print("FAIL: web/_core/data/settings-defaults.php is missing; run tools/settings-defaults-generate.py")
        return 1
    out = subprocess.run(
        [php, "-r", "echo json_encode(require $argv[1], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);", "--", str(DATA)],
        capture_output=True, text=True,
    )
    if out.returncode != 0:
        print("FAIL: settings-defaults.php could not be loaded: " + (out.stderr or out.stdout).strip()[:400])
        return 1
    have = json.loads(out.stdout)
    problems = findings(want, have, DATA.read_text(encoding="utf-8"), gen.render(want))
    for key in have:
        if gen.SECRET_NAME.search(key.rsplit(".", 1)[-1]) is not None:
            problems.append(f"{key} looks like a secret and must not be in settings-defaults.php")
    if problems:
        print("FAIL: settings-defaults.php is out of step with web/_sql/full_schema.sql")
        for p in problems:
            print("  - " + p)
        print("  Run: python3 tools/settings-defaults-generate.py")
        return 1
    print(f"OK: settings-defaults.php holds all {len(want)} shipped values and nothing else.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
