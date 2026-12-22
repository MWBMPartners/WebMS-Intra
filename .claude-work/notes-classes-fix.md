# Fixes for the round 2 check of attendance classes and denominations (22 December 2026)

Source: `.claude-work/check-classes-denominations.md`. Codex has not reviewed this.

| # | Finding | What was done | Test that fails on the old code |
|---|---|---|---|
| 1 | Switching "Count by who" lost old counts on the next edit | `record.php` draws a class already on the record in the shape it was recorded in (including a class's own session); `AttendanceClasses::judgeLines()` takes the record's lines and accepts that shape; `record/save.php` refuses a save when a class line on the record was never sent back | sections L and L7-L8 of `tools/attendance-classes-recording-selftest.php` (the edit page is read and sent back as a browser would) |
| 2 | "Record anyway" looped when both warnings applied | The hidden field now carries every confirmation given so far, joined by `;` | section M |
| 3 | `classTypeID: 0` skipped the group-name check | `resolveLines()` (page and API) refuses a plain line with no name or over 100 letters, 422 | section N |
| 4 | Help said little about partial class lists | Help page and `api-spec.json` now say a list naming only some classes removes the others | (words only) |
| 5 | Name over 100 letters gave a 500 | The mark made from a name is cut to 90 letters (the name is kept whole, up to 150). Chosen over refusing, because the page promises 150 | `tools/attendance-types-page-selftest.php` F |
| 6 | Renamed "Other" still needs Notes | The edit form for the type marked "Other" says so | same, F |
| 7 | "Copy from last" said "No previous session" | Copies from the latest session that has typed groups; message made true | section O |
| 8 | Test gap, `Denominations::existingTypes()` | A same-name type in another organisation is added first; plant of the filter goes red (2 checks) | `tools/denominations-selftest.php` C |

Not done / limits:
- Finding 8 covers the attendance-type query only; every event type the Adventist offer adds already exists in a fresh database, so the event-type branch has no such check.
- The "form never sent a count" refusal applies only when the service type is unchanged.
- No RELEASE-NOTES.md line: the file holds other people's unfinished edits.
