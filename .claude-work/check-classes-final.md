# Independent check, round 4: attendance class fixes (22 December 2026)

**Verdict: NOT READY.** Both round 3 sequences are fixed. But the new "somebody else changed this record" protection is switched off by any other
refusal that comes first, and the next Save then deletes or reverts the other save's counts and says "Attendance updated successfully". The fix is two
lines, and I tried it: it works.
Checked: commit `8625260` in a clean copy. Codex has not reviewed it. I changed no code and committed nothing.

## Must fix
**1. HIGH, data loss. Any earlier refusal gives an old page a fresh version.**
Where: `web/_apps/attendance/record.php` line 437 (hidden `loadedVersion`), with the redraw at lines 253-269, and `$refuse` in
`web/_apps/attendance/record/save.php` (it does not keep the posted version). After a refusal the page lays the OLD typed values over the stored ones
but writes today's version beside them. The next Save therefore matches and wins. An empty box on the old page counts as "delete this one".

Measured over real HTTP. Record: Primary 11, Adult 33, Kindergarten 4/5/6, Visitors 7, Youth empty. A opens it. B opens it and saves Primary 44, Youth
22, Visitors 70 (total 184). A saves the older page, is refused, and presses Save again on the page as redrawn:

| Why A's first press was refused | After A's second press |
|---|---|
| Form token expired | Youth 22 deleted, Primary 11, Visitors 7, "updated successfully (total: 66)" |
| A typing slip in one count | the same loss, total 66 |
| Date left empty | the same loss, total 66 |
| Another service type picked, then changed back | the same loss, total 66 |
| Nothing else wrong (control) | correct: 184 kept, A is told somebody else changed it |

The first row needs only ONE person: open the record in two tabs and save in one. The form token changes on every accepted save, so the other tab is
always refused for its token first, and the version check never gets to speak. The help sentence "so nobody's numbers are replaced without anyone
seeing" (`web/_apps/help/attendance.php`) and the comment "told so first ... before any narrower refusal" (`save.php` line 344) are untrue until this
is fixed.
*Why the tests miss it:* in their "token" case B adds a brand-new class, which A's old post does not carry. They need a case where B fills or changes
a box that A's page already drew.
*Fix, tried in a scratch copy:* keep the posted `loadedVersion` in `attendance_old`, and when redrawing a refusal that is not the "somebody else" one,
print that version instead of a new one. All five rows then end with 184 kept and A told why; the recording test still passes 169 of 169. Add the
two-tab case and the changed-box case as tests.

## Not blocking (raise as issues, or take with the fix)
2. **MEDIUM-LOW. The "somebody else changed this" page also keeps your old service type and event, and does not say so.** Measured: B moves a plain
  record to another type and date; A is refused; the page offers A's old type and date; A saves, and the record goes back to the old type. The message
  names date, time and notes, but not type or event. With two editors this silently puts the counts back under the other service. *Fix:* show the
  stored type and event, or name them.
3. **LOW, narrow. The version is worked out long after the counts are read** (`record.php`: counts near line 103, version at 437). A save landing in
  that gap gives old numbers with a new version. By reading only. *Fix:* work it out before reading the counts, so the gap can only cause a refusal.
4. **LOW. Unsaved typing in class boxes is dropped when a wrong type is picked and refused.** Primary changed from 11 to 12, wrong type, refused, type
  changed back: the box shows 11. A box emptied on purpose comes back the same way. No stored count is lost and the number is on the screen, but
  nothing says so.
5. **LOW. The API update** has no version check, and an update that sends only counts does not take the session's row lock, so it can still cross with
  a page save at the same instant. The API is older than this change.
6. **LOW, wording. API description:** "a count by who the session already holds is accepted back even if the class has stopped counting by who" is now
  true only while the service type stays the same.

## Checked and found right
- **Round 3 finding 1** (type changed and changed back) and **finding 2** (a class added by somebody else): fixed.
- **Emptying on purpose:** a class box and one by-who box emptied, refused for the token, saved again: only those two go.
- **False refusals:** double and outer spaces, tabs, emoji, empty notes, a time with seconds, no time: each saved first time. A refusal because
  somebody added a plain group is right, because the save rewrites those lines too. The version is read under one database clock setting, so the time
  zone and clock changes do not move it.
- **No version sent:** unchecked, but only an old page or a hand-made post by somebody already allowed to edit; the "did not send this back" guard
  still runs. Not a way past any permission.
- **New type's boxes:** filled by class number, so a count stays with its own class. Moving a record with class counts into a class's own session is
  refused. The by-who boxes of a class's own session are filled only for a type drawn with them, and moving such a record is refused. I found no count
  given silently to a class nobody chose.
- **Permission order:** the checks above it depend only on what was posted, so a real and a made-up number get the same answer. `AttendanceAccess`
  test green. API: stored shape and words are used only while the type is unchanged.

## Tests I ran (fresh database each, PHP 8.3, MariaDB 10.11), all green
Recording 169, classes 112, record 88, access, walk-ins, list filter 44, types page 73, short codes 45, report figures 129, report page 132, report
formats 164, report PDF 151, record browser 20, label browser 19, report browser 46. All 111 audit scripts pass.

**My planted faults** (scratch copies, against the recording test; please add a check for the emptied box):

| Fault | Caught? |
|---|---|
| Redraw no longer starts from the stored lines | yes (5 checks) |
| Both version checks removed | yes |
| The page no longer sends its version | yes |
| Permission checked after the count guard | yes (2 checks) |
| **A box emptied on purpose is filled again on redraw** | **NO, 169 of 169** |
| **Only the check under the row lock removed** | **NO, 169 of 169** (the builder's notes say so) |
| Finding 1 itself (the code as committed) | NO |

**Not checked:** MySQL (no Docker here), PHP 8.4 / 8.5. Finding 1 was driven over HTTP, not by clicking in a browser.
