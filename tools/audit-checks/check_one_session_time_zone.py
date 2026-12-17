#!/usr/bin/env python3
"""Only DbServer and DbBackup may set the database session's time zone (#1232).

Every moment the portal stores is UTC. That is true because
web/_core/DbServer.php puts each connection into '+00:00' as it is opened, and
because nothing afterwards moves it. One `SET time_zone` in a page or a job
(to an organisation's zone, say, to make a query "easier") would start writing
rows on a different clock beside the UTC ones, and nobody could tell the two
apart later. web/_core/DbBackup.php is the other permitted place: it pins the
zone a snapshot was written in while it reads or restores that snapshot, and
puts it back.

What this cannot see: a statement built from pieces ('SET time' . '_zone').

Exit 0 when clean, 1 with the offending lines otherwise.
"""
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
WEB = ROOT / 'web'
ALLOWED = {
    'web/_core/DbServer.php',
    'web/_core/DbBackup.php',
}
# SET time_zone, SET SESSION time_zone, SET @@time_zone, SET @@session.time_zone,
# SET GLOBAL time_zone, and time_zone as a later item in one SET list.
PATTERN = re.compile(
    r'\bSET\b[^;\n]*?(?:@@(?:session\.|global\.)?)?\btime_zone\s*:?=', re.IGNORECASE)

problems = []
found = set()
for path in sorted(WEB.rglob('*')):
    if path.suffix.lower() not in ('.php', '.sql') or not path.is_file():
        continue
    rel = path.relative_to(ROOT).as_posix()
    text = path.read_text(encoding='utf-8', errors='replace')
    for number, line in enumerate(text.splitlines(), 1):
        if PATTERN.search(line):
            if rel in ALLOWED:
                found.add(rel)
            else:
                problems.append(f'{rel}:{number}: {line.strip()[:160]}')

# The other direction: a listed file that no longer sets the zone. For
# DbServer that would mean the fix itself has gone.
for rel in sorted(ALLOWED - found):
    problems.append(f'{rel}: expected to contain `SET time_zone` and does not')

if problems:
    print('FAIL: the database session time zone is set in the wrong place, or not set at all.')
    for p in problems:
        print('  ' + p)
    sys.exit(1)

print('OK: only DbServer and DbBackup set the database session time zone.')
