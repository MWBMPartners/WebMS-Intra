# Independent check, round 3: attendance class fixes (22 December 2026)

**Verdict: NOT READY.** The fixes for round 2 work as described, but two ways remain for a normal edit to lose class
counts and then say "Attendance updated successfully". Findings 1 and 2 share one cause in one file, so one small fix covers
both. Finding 3 is small and should go with them.

Checked: `1f1507f..e62e9ea`, attendance and denomination files only, from a clean copy of the commit. Codex has not
reviewed this. I changed no code and committed nothing.

## Must fix

**1. HIGH, data loss. After ANY refused edit in which the service type was changed, changing it back empties every class box.**
`web/_apps/attendance/record.php`: `$prefill` is taken only from what was posted (`$old`), and a panel is filled only when it
is the selected type (`$active === true ? ... : ''`). The panel of the record's own type is then drawn blank.
Measured over HTTP: record with Primary 11, Youth 22, Adult 33, Kindergarten 4/5/6, Visitors 7 (88 people).
Edit, choose another type, Save. The page answers "This record holds counts for classes of its present service type... Nothing
was saved." Choose the original type again (the obvious next step), Save.
Result: "Attendance updated successfully (total: 7)". **81 people gone.** The new guard passes, because the blank boxes WERE sent.
Older than these fixes, but the same harm as round 2's finding 1 by another road, and nothing tests it.

**2. HIGH, data loss. The new "did not send back" refusal protects a count for one press only.**
Same cause. After that refusal the page is redrawn from the old post, so the box the message is about is drawn EMPTY.
Measured: administrator A opens an edit; B adds a new class and saves 15 for it on the same record; A saves and is refused
(right, and it names the class). A's page now shows that class with an empty box and does not say 15. A presses Save again:
"updated successfully (total: 88)", and the 15 is deleted. An "expired form token" refusal of the same stale form does it too,
without even naming the class (also measured).

*Fix for both:* in `record.php`, when redrawing a refused EDIT, start `$prefill` from the stored lines and lay the posted
values over them only where the field was really posted; and fill the record's own panel from it even when another type is
selected. *Tests:* the two sequences above, sending back what the page drew.

**3. LOW-MEDIUM, access. The new guard speaks before the permission check (new in this change).**
`record/save.php`: the guard (and the older type-change check) runs above `AttendanceAccess::mayViewTotals()`. A member who
gets 404 for the edit page can post an update and is told "This record holds a count (Primary ...)"; a made-up number gets
"Attendance session not found." No numbers leak, but it tells them the session exists, its type, and a class it counted. That
breaks D-109, which the comment beside the check quotes. *Fix:* move the permission and ownership checks above the first read
of `existingLines()`.

## Not blocking (raise as issues)

4. **MEDIUM, data loss, narrow. Moving a record up to a parent type drops its class counts.** `whyTypeChangeRefused()` allows
   the change when the classes sit below the new type too, but the form's new panel is blank and the guard is skipped when the
   type changes. Measured with three levels: a "Children" session with Primary 11, Kindergarten 4, Visitors 2, changed to
   "Sabbath School": saved, total 2. It needs the middle type to be a one-session service, which is unusual, and the boxes are
   visibly blank. The fixer's notes list it as a limit. Simplest cure: run the guard whatever the type.
5. **LOW, dead end. The form draws boxes it then refuses.** Kindergarten recorded with only "Children 4", split then switched
   off: three boxes are drawn, and typing 2 leaders gives "is not counted by who". Nothing is lost. Accept any kind of person
   for a class already recorded by who.
6. **LOW, API. A by-who count can be moved to a class that does not count by who (newly allowed).** Own-class session with
   members 3, split off; an update with `serviceTypeID` of Youth plus `who: members, 3` answers 200, and Youth then holds a
   line labelled "Own Class - Children". The page refuses this. Honour the stored shape only when the type is unchanged, and
   do not reuse the stored words for another class. A caller must ask for it, so nothing is lost by accident.
7. **Two people editing one record: the last save wins, silently.** B fills an empty Youth box with 22, A saves an older page,
   Youth is gone (measured). Older than this work, and true of typed groups too. Cure: a "changed since you opened it" check.

## Checked and found right

- **Split on, off, on:** four flips of two classes in opposite directions, saving the real edit page each time: nothing lost.
- **Class switched off, renamed and its split off, together:** every count and its words of the day survive an edit.
- **Clearing on purpose is not blocked:** emptying a box removes only that line, for a switched-off class too. Emptying all three
  by-who boxes and saving, then reopening, gives the one-number box (9 typed and saved). No lock-out.
- **Deleting a type:** no such action exists, and the database refuses it for a class on a record.
- **Record anyway:** both keys hold the type and the date, so a confirmation is not good for another date or class. Keys are
  read only when "Record anyway" is pressed. Both warnings together: saved in two presses.
- **Long names:** two that start the same both save, each with its own mark, unique per organisation. "Other" is untouched.
- **API:** after the split goes off, a new session or a NEW kind of person is still refused. Another organisation's class is
  refused everywhere. `classTypeID: 0` with no name gives 422.
- **Help and API description:** the changed sentences are true (one exception, the wider acceptance in finding 6).

## Tests I ran (fresh database each, PHP 8.3, MariaDB 10.11), all green

Recording 131, list filter 44, types page 73, classes 112, record 88, record browser 20, label browser 19, access 41,
walk-ins 71, short codes 45, report figures 129, report page 132, report formats 164, report browser 46, denominations 52,
offers 36, settings locks 369, erasure catalogue 118, help pages. All 111 audit scripts pass.

**My planted faults** (scratch copies):

| Fault | Caught? |
|---|---|
| Missing-count refusal removed, or skipped when any class box was sent | yes (2 checks each) |
| `resolveLines()` accepts another organisation's class | yes (8 or more) |
| "Class and service" confirmation carries across dates | yes (3) |
| "Same service" confirmation carries across dates | yes, by the record test (4); the recording test misses it (131 of 131) |
| API takes a new by-who line once a record has any | yes (1) |
| Mark no longer cut to 90 | yes (2) |

None of findings 1 to 6 turns any test red.

**Not checked:** MySQL (no Docker here), PHP 8.4 / 8.5, two saves at the very same instant. Findings 1 and 4 were driven over
HTTP sending the fields the page's script would enable, not by clicking in a browser. The report PDF test was not re-run,
because its code did not change.
