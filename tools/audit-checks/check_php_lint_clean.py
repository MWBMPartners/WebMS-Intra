#!/usr/bin/env python3
r"""
-------------------------------------------------------------------------------
 File:        tools/audit-checks/check_php_lint_clean.py
 Description: A STRICT PHP lint. Runs `php -l` over every PHP file and fails on
              ANYTHING it prints other than "No syntax errors detected in ...",
              so a deprecation notice is a failure (plain `php -l` exits 0 for
              one). Can also insist on which PHP version is running.
 Package:     Portal\\Tools\\AuditChecks
 Author:      MWBM Partners Ltd (t/a MWservices)
 Copyright:   2026-present MWBM Partners Ltd (t/a MWservices) - All Rights Reserved
 Version:     1.0.0
-------------------------------------------------------------------------------

WHY THIS EXISTS
    `php -l` judges by its exit code, and the exit code is 0 for a DEPRECATION.
    On PHP 8.6 the compile-time deprecations (a function called `is`, `return`
    inside `finally`, `"${x}"` ...) are printed and then ignored by a lint that
    only looks at the exit code. This script reads what `php -l` SAYS instead.

USAGE
    python3 -I tools/audit-checks/check_php_lint_clean.py [--root web]
                                                         [--expect-series 8.6]
    python3 -I tools/audit-checks/check_php_lint_clean.py --self-test

EXIT CODES
    0  every file linted with nothing but "No syntax errors detected"
    1  a file printed anything else (syntax error, deprecation, warning)
    2  refused: no PHP files found, the running PHP is not the series asked
       for, or php could not be started. A refusal is never a pass.

    --expect-series exists because setup-php switches the active PHP; a step
    that was meant to lint on 8.6 and quietly linted on 8.4 again looks like
    coverage and is a duplicate (see php-static-analysis.yml).

    Works under any PHP from 8.3 to 8.6 (the pull-request job runs the
    self-test on the runner's own PHP). vendor/_vendor/_libraries folders are
    skipped because they are other people's code.
"""
from __future__ import annotations

import argparse
import os
import subprocess
import sys
import tempfile
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent.parent
SKIP_DIRS = {"vendor", "_vendor", "_libraries"}
OK_PREFIX = "No syntax errors detected in "
# Show errors on stdout and report everything, whatever the ini says.
PHP_FLAGS = ["-d", "display_errors=stdout", "-d", "error_reporting=-1",
             "-d", "log_errors=0", "-l"]


class Refusal(Exception):
    """Raised when the check cannot give an honest answer (exit 2)."""


def running_series() -> str:
    try:
        out = subprocess.run(
            ["php", "-r", "echo PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;"],
            capture_output=True, text=True, timeout=30)
    except (OSError, subprocess.SubprocessError) as exc:
        raise Refusal(f"could not start php: {exc}")
    if out.returncode != 0:
        raise Refusal("php -r failed: " + out.stderr.strip())
    return out.stdout.strip()


def php_files(root: Path) -> list[Path]:
    found = []
    for dirpath, dirnames, filenames in os.walk(root):
        dirnames[:] = [d for d in dirnames if d not in SKIP_DIRS]
        for name in filenames:
            if name.endswith(".php"):
                found.append(Path(dirpath) / name)
    return sorted(found)


def lint_one(path: Path) -> list[str]:
    """Return the offending output lines for one file (empty = clean)."""
    try:
        run = subprocess.run(["php", *PHP_FLAGS, str(path)],
                             capture_output=True, text=True, timeout=120)
    except (OSError, subprocess.SubprocessError) as exc:
        return [f"{path}: could not run php: {exc}"]
    lines = [ln for ln in (run.stdout + run.stderr).splitlines() if ln.strip()]
    bad = [ln for ln in lines if not ln.startswith(OK_PREFIX)]
    # A non-zero exit with nothing printed is still a failure.
    if run.returncode != 0 and not bad:
        bad = [f"{path}: php -l exited {run.returncode} with no output"]
    # A clean file prints its "No syntax errors" line; none at all means php
    # did not really lint it.
    if not bad and not any(ln.startswith(OK_PREFIX) for ln in lines):
        bad = [f"{path}: php -l printed no verdict"]
    return bad


def check(root: Path, expect: str | None) -> int:
    series = running_series()
    if expect is not None and series != expect:
        raise Refusal(f"expected PHP {expect} to be active, but it is {series}")
    files = php_files(root)
    if not files:
        raise Refusal(f"no PHP files found under {root}")
    problems: list[str] = []
    with ThreadPoolExecutor(max_workers=8) as pool:
        for bad in pool.map(lint_one, files):
            problems.extend(bad)
    if problems:
        print(f"FAIL: PHP {series} printed something other than "
              f"'{OK_PREFIX}...' ({len(problems)} line(s)):")
        for line in problems[:200]:
            print("  " + line)
        return 1
    print(f"OK: {len(files)} PHP files linted clean on PHP {series}.")
    return 0


def self_test() -> int:
    me = Path(__file__).resolve()
    failures = 0

    def run(args: list[str]) -> int:
        return subprocess.run([sys.executable, "-I", str(me), *args],
                              capture_output=True, text=True).returncode

    def expect(label: str, got: int, want: int) -> None:
        nonlocal failures
        ok = got == want
        print(f"  {'ok  ' if ok else 'FAIL'} {label}: exit {got} (wanted {want})")
        if not ok:
            failures += 1

    series = running_series()
    with tempfile.TemporaryDirectory() as td:
        base = Path(td)

        def mk(name: str, body: str) -> str:
            d = base / name
            d.mkdir()
            (d / "a.php").write_text(body)
            return str(d)

        expect("clean file", run(["--root", mk("clean", "<?php\necho 'x';\n")]), 0)
        expect("syntax error", run(["--root", mk("syn", "<?php\necho ;;(\n")]), 1)
        # "${x}" is deprecated since 8.2 and reported by -l at compile time.
        expect("${x} interpolation (deprecation)",
               run(["--root", mk("dep", '<?php\n$x = 1;\necho "${x}";\n')]), 1)
        expect("wrong --expect-series",
               run(["--root", mk("ser", "<?php\n"), "--expect-series", "7.0"]), 2)
        expect("matching --expect-series",
               run(["--root", mk("ser2", "<?php\n"), "--expect-series", series]), 0)
        empty = base / "empty"
        empty.mkdir()
        expect("empty folder", run(["--root", str(empty)]), 2)
        # A file under a skipped folder is not linted: a broken vendored file
        # must not fail us, and must not count as "a file was found".
        vend = base / "vend"
        (vend / "vendor").mkdir(parents=True)
        (vend / "vendor" / "b.php").write_text("<?php echo ;;(\n")
        expect("only a vendor file", run(["--root", str(vend)]), 2)
    print("self-test: " + ("PASSED" if failures == 0 else f"{failures} FAILED"))
    return 0 if failures == 0 else 1


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    ap.add_argument("--root", default="web")
    ap.add_argument("--expect-series", default=None)
    ap.add_argument("--self-test", action="store_true")
    args = ap.parse_args()
    if args.self_test:
        return self_test()
    root = Path(args.root)
    if not root.is_absolute():
        root = REPO / root
    try:
        return check(root, args.expect_series)
    except Refusal as exc:
        print(f"REFUSED: {exc}")
        return 2


if __name__ == "__main__":
    sys.exit(main())
