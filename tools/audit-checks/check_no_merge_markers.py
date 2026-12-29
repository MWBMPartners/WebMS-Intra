#!/usr/bin/env python3
# Path: tools/audit-checks/check_no_merge_markers.py
"""
No merge-conflict marker may be left in any tracked file.

Why: in December 2026 a merge left a bare "=======" line in
web/_sql/full_schema.sql. The install script stopped with ERROR 1064, so a new
installation could not build its tables, and every other audit check was
green: `php -l` does not read SQL, and the checks that read the install script
read past a line they do not understand. It first looked only under web/ and
tools/; on 26 December 2026 docs/decisions/README.md was pushed with markers
in it, so it now reads every tracked file (#1279).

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
import tempfile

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
    # #1279: a Markdown file under docs/, far from web/ and tools/, is read.
    with tempfile.TemporaryDirectory() as tmp:
        os.makedirs(os.path.join(tmp, 'docs'))
        with open(os.path.join(tmp, 'docs', 'a.md'), 'wb') as handle:
            handle.write(b'x\n<<<<<<< HEAD\n')
        subprocess.run(['git', '-C', tmp, 'init', '-q'], check=True)
        subprocess.run(['git', '-C', tmp, 'add', '-A'], check=True)
        cases.append(('docs/a.md', ['docs/a.md:2']))
        got = scan(tmp)[1]
        if got != ['docs/a.md:2']:
            bad += 1
            print(f'NOT OK: a marker in docs/a.md gave {got}')
    print(f'self-test: {len(cases) - bad} of {len(cases)} cases right')
    return 1 if bad else 0


def scan(root: str):
    """(how many tracked files, where the markers are), or None if git cannot list them."""
    listed = subprocess.run(
        ['git', '-C', root, 'ls-files', '-z'],
        capture_output=True, check=False,
    )
    names = [n for n in listed.stdout.decode('utf-8', 'surrogateescape').split('\0') if n]
    if listed.returncode != 0 or not names:
        return None
    found = []
    for name in names:
        path = os.path.join(root, name)
        if os.path.islink(path) or not os.path.isfile(path):
            continue
        with open(path, 'rb') as handle:
            found += [f'{name}:{line}' for line in marker_lines(handle.read())]
    return len(names), found


def main() -> int:
    if '--self-test' in sys.argv[1:]:
        return self_test()
    answer = scan(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
    if answer is None:
        print('FAIL: git could not list the tracked files, so nothing was checked.')
        return 1
    count, found = answer
    if found:
        print('FAIL: merge-conflict markers are still in these files:')
        for where in found:
            print(f'  {where}')
        return 1
    print(f'OK: no merge-conflict marker in {count} tracked files.')
    return 0


if __name__ == '__main__':
    sys.exit(main())
