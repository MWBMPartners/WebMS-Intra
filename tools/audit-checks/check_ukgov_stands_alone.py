#!/usr/bin/env python3
"""
CI guard — the UK services library must not lean on the portal.

`web/_core/ukgov/` (the UK government services) and `web/_core/connections/`
(the general part it stands on) are written so that they can later be lifted
out and used by another product. That only works while NOTHING in them reaches
for the portal: no portal class, setting or constant, no database, no session,
no log, no request data. Everything they need (a key, the thing that fetches an
address) is handed to them.

THIS FILE DOES NOT DO THE CHECKING. It starts the real check, which belongs to
the library and lives with the library's own tests:

    php tools/ukgov/tests/stands-alone.php

and passes its answer on. It exists so that the check is found where every
other check of this repository is found, and runs with them.

HOW THE REAL CHECK READS. It uses PHP's own tokens and a short list of what
the libraries MAY use, through `tools/stands-alone-reader.php`, which the mail
library's check shares (so the two cannot drift apart). It proves itself first
on planted files. Its header says what it cannot see.

WHAT THIS WRAPPER CANNOT DO: run without PHP. If `php` is not found it FAILS
and says so; it never reports a pass for a check that did not run.

Exit code:
  0 — the real check ran, proved itself and found nothing.
  1 — a finding, the check failed its own proof, or PHP could not be started.
      (--strict is accepted and changes nothing: this check always fails on a
      finding.)

Usage:
  python3 tools/audit-checks/check_ukgov_stands_alone.py [--strict]
"""

from __future__ import annotations

import shutil
import subprocess
import sys
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]
REAL_CHECK = REPO_ROOT / "tools" / "ukgov" / "tests" / "stands-alone.php"


def main() -> int:
    if [a for a in sys.argv[1:] if a != "--strict"]:
        print(__doc__)
        return 1
    php = shutil.which("php")
    if php is None:
        print("PHP was not found, so the stand-alone check of the UK services library did NOT run. That is a failure, not a pass.")
        return 1
    if not REAL_CHECK.is_file():
        print(f"The real check is missing: {REAL_CHECK}. Nothing was checked, and that is a failure, not a pass.")
        return 1
    finished = subprocess.run([php, str(REAL_CHECK)], capture_output=True, text=True)
    print(finished.stdout, end="")
    print(finished.stderr, end="", file=sys.stderr)
    # A crash must not look like a pass: the real check's last line has to be there as well as exit code 0.
    if finished.returncode == 0 and "the check reached its end" not in finished.stdout:
        print("The real check ended with exit code 0 but never said it reached its end. Treated as a failure.")
        return 1
    return 0 if finished.returncode == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
