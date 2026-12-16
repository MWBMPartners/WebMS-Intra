#!/usr/bin/env python3
# Path: tools/audit-checks/check_no_merge_markers.py
"""
No merge-conflict marker may be left in a tracked file under web/ or tools/.

Why: in December 2026 a merge left a bare "=======" line in
web/_sql/full_schema.sql. The install script stopped with ERROR 1064, so a new
installation could not build its tables, and every other audit check was
green: `php -l` does not read SQL, and the checks that read the install script
read past a line they do not understand.

What it looks for, at the very start of a line: "<<<<<<< " or ">>>>>>> " (seven
characters and a space, as git writes them) and a line that is exactly
"=======". A longer rule of equals signs, as used in comments, is not a marker.

What it cannot see: a conflict resolved wrongly with the markers removed.

    python3 tools/audit-checks/check_no_merge_markers.py
    python3 tools/audit-checks/check_no_merge_markers.py --self-test
"""
import os
import re
import subprocess
import sys

MARKER = re.compile(rb'^(<<<<<<< |=======\r?$|>>>>>>> )', re.MULTILINE)


def marker_lines(data: bytes) -> list[int]:
    """The 1-based numbers of the lines of `data` that are conflict markers."""
    return [data.count(b'\n', 0, m.start()) + 1 for m in MARKER.finditer(data)]


def self_test() -> int:
    cases = [
        (b'a\n<<<<<<< HEAD\nb\n', [2]),
        (b'a\n=======\nb\n', [2]),
        (b'a\r\n=======\r\nb\r\n', [2]),
        (b'=======', [1]),
        (b'a\nb\n>>>>>>> other-branch\n', [3]),
        (b'-- =======\n', []),
        (b'==========\n', []),
        (b'======= heading\n', []),
        (b'  =======\n', []),
        (b'x <<<<<<< HEAD\n', []),
    ]
    bad = 0
    for data, want in cases:
        got = marker_lines(data)
        if got != want:
            bad += 1
            print(f'NOT OK: {data!r} gave {got}, wanted {want}')
    print(f'self-test: {len(cases) - bad} of {len(cases)} cases right')
    return 1 if bad else 0


def main() -> int:
    if '--self-test' in sys.argv[1:]:
        return self_test()
    root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
    listed = subprocess.run(
        ['git', '-C', root, 'ls-files', '-z', '--', 'web', 'tools'],
        capture_output=True, check=False,
    )
    names = [n for n in listed.stdout.decode('utf-8', 'surrogateescape').split('\0') if n]
    if listed.returncode != 0 or not names:
        print('FAIL: git could not list the files under web/ and tools/, so nothing was checked.')
        return 1
    found = []
    for name in names:
        path = os.path.join(root, name)
        if os.path.islink(path) or not os.path.isfile(path):
            continue
        with open(path, 'rb') as handle:
            found += [f'{name}:{line}' for line in marker_lines(handle.read())]
    if found:
        print('FAIL: merge-conflict markers are still in these files:')
        for where in found:
            print(f'  {where}')
        return 1
    print(f'OK: no merge-conflict marker in {len(names)} tracked files under web/ and tools/.')
    return 0


if __name__ == '__main__':
    sys.exit(main())
