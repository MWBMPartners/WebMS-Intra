# Attendance classes, round 3 fixes (22 December 2026)

Findings from `.claude-work/check-classes-fixes.md`. Codex has not reviewed this.

1. **Redraw after a refused edit** (`record.php`): boxes start from the STORED lines; what was posted is laid over them
   only for fields the refused post carried; every class panel is filled, not just the chosen type's. Fixes both the
   "type changed, then changed back" loss (88 became 7) and the "refused box comes back empty" loss (findings 1 and 2).
2. **Two people, one record** (finding 7, no schema change): the edit form carries `loadedVersion`, a hash of the
   session's fields and every count line (`AttendanceClasses::versionOf()`). `record/save.php` compares it before any
   narrower refusal and again under the row lock. A mismatch is refused in plain words; the redraw keeps date, time
   and notes but shows the SAVED counts (laying typed counts over newer ones would revert the other person silently on
   the second press). A post with no version is not checked (old pages, hand-made posts).
3. **Permission before reading** (finding 3): the mayViewTotals and ownership checks now run before the first
   `existingLines()` read, so a real and a made-up session number get the same answer (D-109).
4. **Moving a record to another type** (finding 4): the "was it sent" guard now runs when the type changes too, with
   its own sentence, and the new type's boxes are drawn filled with the counts the record holds.
5. **Kinds of person** (finding 5, the "draw only what is accepted" fix): a class or own count recorded by who whose
   split is now off draws only the kinds the record holds.
6. **API** (finding 6): a record's stored shape and words are honoured only while the type is unchanged
   (`AttendanceClasses::resolveLines()`); the page and the API share it.

Not done / limits: the version check cannot be tested for two saves at the very same instant (one worker); the
in-transaction recheck is a backstop for that and is not driven. A browser was not used: the tests read the real edit
page and send back what it drew, choosing a type the way the page's script would.
