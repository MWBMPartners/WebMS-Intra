# Independent check, round 5: attendance class fixes (22 December 2026)

**Verdict: NOT READY, for one small thing.** The round 4 fault is fixed, and I could not defeat it. But the page's new sentence says it shows the saved
**event**, and for an event more than 30 days from today it does not: it shows "No linked event", and the next Save deletes the link. That loss is older
than this change and also happens on an ordinary edit by one person, so it may be fixed as its own small commit; it should not be left.
Checked: commits `aebd134` and `ca7bc77` in a clean copy. Codex has not reviewed them. I changed no code and committed nothing.

## Must fix
**1. MEDIUM, stored data lost with a success message. Saving an edit removes the event link when the event is over 30 days away.**
Where: `web/_apps/attendance/record.php`, the "Recent events for linking" query (30 days either side of today, published, visible to the viewer) and the
event list drawn from it. A stored event outside that list is not drawn, so the form sends "none" and `record/save.php` stores none.
Measured over HTTP: a record linked to an event; the event is then 60 days past; one person changes one count and saves: "updated successfully", link gone.
The same for an event 45 days ahead; kept for one 5 days past. By reading, an unpublished event, or one the editor may not see, goes the same way.
After "Somebody else changed this" (B links the older event): the page says it shows the saved event, shows none, and A's Save deletes B's link.
*Fix:* always add the record's own stored event to the list (if the editor may not see it, a neutral line such as "The event already linked"). Add a test.

## Not blocking (raise as issues, or take with the fix)
2. **LOW, untrue message.** The new notice "The counts you typed for the service type you picked are not carried over ... Please type them again"
  (`record.php`, `$typedForOtherType`) also appears when they ARE carried over. Measured: plain record, pick Sabbath School, Primary 13, date left empty,
  Save: the page still has Sabbath School chosen and Primary 13 in its box, and saves correctly, under a notice saying the opposite. It also appears
  when somebody else moved the record and this person picked nothing. *Fix:* show it only when the chosen type's panel lacks something that was typed.
3. **LOW, narrow gap.** The version is read before the counts but AFTER the session row, so a save landing between those two reads gives old type, event,
  date and notes with a new version. Forced in a scratch copy: B's date and notes were silently put back to the old ones. *Fix:* move the
  `versionOf()` call above the first `SELECT s.*`. The comment there speaks only of the counts.
4. **LOW, wording.** "Somebody else changed this record" is also said to one person working alone: press Save twice, get "expired form token", press Save
  again. Nothing is lost. "This record was changed after you opened it (perhaps by you in another tab)" would be true every time.
5. **LOW.** With no version sent (a page opened before this release, or a hand-made post), a refusal redraws old values beside today's version, and the next
  Save replaces the other person's (Youth 99 went back to 22). Such a post was never checked anyway. *Fix:* print an empty or "unknown" version.
6. **LOW, by reading.** `api/update.php` ignores what its new lock query answers, so a session deleted at that instant is still written to and the answer is
  200; and the lines it judges are read before the lock. *Fix:* answer 404 when the lock finds no row.

## What I tried against the round 4 fix (real HTTP, two administrators each with their own browser session)
Nine kinds of refusal: expired token, slip in a class count, slip in a by-who count, empty date, bad time, missing plain count, missing group name, wrong
type changed back, no type. Each three ways: one editor; two editors; two editors with two refusals in a row. **27 of 27 right:**
- one editor: the second press saves, with the right numbers;
- two editors: the second press changes nothing, every number and note of B's is kept, and A is told;
- then, on the page now shown, A types only Primary 55 and saves: only Primary changes, all B's other numbers and the note stay.

Also right: boxes emptied on purpose, then a refusal, then Save: only those go (one editor), or nothing goes and A is told (two). Permission taken away
part-way: "not found", nothing kept or shown; given back later: the old page is still refused. The "somebody else" page shows the stored type, date, time,
notes and counts. The duplicate warning exists only for a new record, which has no version.
**Locks:** page and API both take the session row first, inside a transaction. 120 page saves crossed with 120 API count replacements on a six-worker server:
no deadlock, no error, no mixed result (92 page saves went in, 28 were told the record had changed).

## Tests I ran (fresh database each, PHP 8.3, MariaDB 10.11), all green
Recording 189, record 88, classes 112, access, record browser 20, label browser 19, report browser 46. All 111 audit scripts pass.

**My planted faults** (scratch copies, against the recording test):

| Fault | Caught? |
|---|---|
| Posted version dropped from `attendance_old` | yes, 8 checks |
| Today's version printed after a refusal | yes, 9 checks |
| "Somebody else" page shows the stored type but the OLD date, time, event and notes | **NO check went red.** The run stopped only because a planted fault of its own could not find its line. Only the type is tested |
| API lock removed | **NO, 189 of 189** |
| Version read after the counts again | **NO, 189 of 189** |

**Not checked:** MySQL (no Docker here), PHP 8.4 / 8.5. The refusals were driven over HTTP, not by clicking in a browser.
Command: `SELFTEST_DB_NAME=selftest_... php tools/attendance-classes-recording-selftest.php`; my own cases used that file's helpers in a scratch script.
