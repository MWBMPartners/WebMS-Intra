#!/usr/bin/env python3
"""
Every code path that CHANGES an event keeps the noticeboard notice built from it in step (#1257, package PE).

Path: tools/audit-checks/check_event_writers_refresh_notice.py

WHY THIS EXISTS
---------------
A notice sent from an event is a COPY (`tblNoticeboardPosters.eventID`). It follows the event only when somebody calls
`NoticeboardEvents::refreshEvent()` after the event changes. Five writers did not (bulk status on a series, a rejected
suggestion, bringing back a hidden date, changing a series' pattern, and the cancellation reason's writer), so a notice
ticked for the PUBLIC WEBSITE stayed on it after its event went back to a draft, until the mail job's sweep ran, and for
ever where that job is not scheduled. The sweep is the safety net, not the plan.

WHAT IT CHECKS
--------------
Every file under web/ that holds an `UPDATE tblEvents` statement (in PHP code, comments ignored) must either

  * call `NoticeboardEvents::refreshEvent(` somewhere in the same file, or
  * be named in ON_PURPOSE below with the reason it does not need to.

It fails BOTH ways: a writer with neither, and an ON_PURPOSE entry that has gone stale (the file no longer updates
tblEvents, or now DOES call refreshEvent so the entry is dead weight). Presence only: it cannot tell that the call
reaches every path of a file (that is what tools/noticeboard-event-send-selftest.php section I drives), and it cannot
see a statement built from a variable table name.

Usage: python3 tools/audit-checks/check_event_writers_refresh_notice.py [--self-test]
"""
from __future__ import annotations

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]

# file (relative to the repository root) -> why a notice does not need refreshing there.
ON_PURPOSE = {
    'web/_apps/calendar/manage/series.php': 'only clears seriesID, which no notice shows',
    'web/_core/FeedResolver.php': 'imported events only: an imported event is never sent to a board (send refuses it)',
    'web/_core/FeedImporter.php': 'imported events only: an imported event is never sent to a board (send refuses it)',
    'web/_core/Events.php': 'a bulk relabel of the zone name across the organisation; the mail job\'s sweep brings every notice in step',
    'web/_core/GdprEraser.php': 'empties the suggester\'s name and address, which no notice shows',
    'web/_core/EventCancelReason.php': 'writes only the cancellation reason, which no notice shows (the status is changed, and refreshed, by its callers)',
}

UPDATE = re.compile(r'UPDATE\s+`?tblEvents`?\b', re.IGNORECASE)
REFRESH = re.compile(r'NoticeboardEvents\s*::\s*refreshEvent\s*\(')


def code_only(text: str) -> str:
    """The text with block comments and whole-line comments removed (a docblock naming the call is not the call)."""
    text = re.sub(r'/\*.*?\*/', lambda m: '\n' * m.group(0).count('\n'), text, flags=re.S)
    return '\n'.join(l for l in text.split('\n') if not re.match(r'\s*(//|#|\*)', l))


def judge(files: dict[str, str], on_purpose: dict[str, str]) -> list[str]:
    problems = []
    for rel, text in sorted(files.items()):
        code = code_only(text)
        updates = UPDATE.search(code) is not None
        refreshes = REFRESH.search(code) is not None
        if rel in on_purpose:
            if updates is False:
                problems.append(f'{rel}: listed ON_PURPOSE but no longer updates tblEvents - remove the entry')
            elif refreshes is True:
                problems.append(f'{rel}: listed ON_PURPOSE but calls refreshEvent - remove the entry')
        elif updates is True and refreshes is False:
            problems.append(f'{rel}: updates tblEvents and never calls NoticeboardEvents::refreshEvent() - call it (never throwing into the writer) or list it in ON_PURPOSE with the reason')
    for rel in on_purpose:
        if rel not in files:
            problems.append(f'{rel}: listed ON_PURPOSE but the file is not there - remove the entry')
    return problems


def read_files() -> dict[str, str]:
    out = {}
    for path in (ROOT / 'web').rglob('*.php'):
        rel = path.relative_to(ROOT).as_posix()
        if rel.startswith('web/_sql/') or '/_vendor/' in rel:
            continue
        out[rel] = path.read_text(encoding='utf-8', errors='replace')
    return out


def self_test() -> int:
    bad = 0

    def expect(name: str, got: list[str], want_count: int) -> None:
        nonlocal bad
        if len(got) != want_count:
            bad += 1
            print(f'  FAIL {name}: wanted {want_count} problems, got {got}')
        else:
            print(f'  ok   {name}')

    w = "<?php $s = $m->prepare('UPDATE tblEvents SET status = ?');"
    r = "NoticeboardEvents::refreshEvent($m, 1, 2);"
    expect('writer with the call passes', judge({'a.php': w + r}, {}), 0)
    expect('writer without the call fails', judge({'a.php': w}, {}), 1)
    expect('backticked statement is seen', judge({'a.php': "'UPDATE `tblEvents` SET x = 1'"}, {}), 1)
    expect('a call only in a comment does not count', judge({'a.php': w + "\n// NoticeboardEvents::refreshEvent(\n/* NoticeboardEvents::refreshEvent( */"}, {}), 1)
    expect('a listed file without the call passes', judge({'a.php': w}, {'a.php': 'x'}), 0)
    expect('a listed file that now calls it is stale', judge({'a.php': w + r}, {'a.php': 'x'}), 1)
    expect('a listed file that no longer updates is stale', judge({'a.php': '<?php echo 1;'}, {'a.php': 'x'}), 1)
    expect('a listed file that is gone is stale', judge({}, {'a.php': 'x'}), 1)
    expect('a file that does not touch tblEvents is fine', judge({'a.php': '<?php echo 1;'}, {}), 0)
    expect('a statement only in a comment is not a writer', judge({'a.php': "// UPDATE tblEvents SET x\n<?php echo 1;"}, {}), 0)
    print('self-test: ' + ('FAILED' if bad else 'passed'))
    return 1 if bad else 0


def main() -> int:
    if '--self-test' in sys.argv:
        return self_test()
    problems = judge(read_files(), ON_PURPOSE)
    if problems:
        print('Event writers that do not keep a noticeboard notice in step:')
        for p in problems:
            print('  - ' + p)
        return 1
    print('OK: every writer of tblEvents refreshes its noticeboard notice or is listed with a reason.')
    return 0


if __name__ == '__main__':
    sys.exit(main())
