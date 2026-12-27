# Independent check, round 6: attendance class fixes (22 December 2026)

**Verdict: READY.** All six round 5 findings are fixed and I could not defeat them. Nothing found blocks.
Checked: commits `5ef7677` and `1f61145`, in a clean copy at `1f61145`. Codex has not reviewed them. I changed no code and committed nothing.
## Not blocking (raise as issues)
1. **LOW, test gap.** No test checks that removing an event link on purpose really removes it. It works today, but with
   `eventID = COALESCE(?, eventID)` planted in `web/_apps/attendance/record/save.php` (the UPDATE), so that a link can never be removed, the recording
   test stays 228 of 228 and the record test 88 of 88. *Fix:* one check: choose "No linked event", Save, the stored link is empty.
2. **LOW, older than this work.** `record/save.php` (the check on the posted event, "Validate the posted eventID") asks only for the same organisation, not
   deleted, not imported. So somebody who may see the totals but is not an administrator can post a draft event's number by hand and read its title and
   date on the edit page. Measured. The attendance list already shows that title, so the new page code opens no new door. `api/update.php` applies the same test.
3. **LOW, narrow.** A link to a deleted event is dropped by the next save. The code says so, but the help page's "always stays in the event list" does not. It
   matters only for a repeating date that is hidden and later brought back.
## What I tried (real HTTP)
| Case | Result |
|---|---|
| Stored event 11 years past, 60 days past, 5 days past, 400 days ahead, draft, members-only | drawn and selected; one edit keeps the link |
| Another organisation's event posted by hand (create, edit, API) | never stored (API answers 400); if already in the row, neither drawn nor named |
| Link removed on purpose, at four distances, directly and with a refusal in between | removed, and stays removed |
| B links or unlinks, A has an older page | A is told, and A's next save keeps B's choice |
| Neutral line, forced (I found no ordinary account that reaches it) | "Linked event #11" only: no title or date anywhere in the page; link kept |
| Somebody saves between the page's version read and its session row, or between that row and the counts | A's save is refused; B's note and count kept |
| Double press of Save | "changed after you opened it (perhaps by somebody else, or by you a moment ago)", which is true |
| No version sent | unchecked, as the help page says: B's link was lost in that case, a stated limit |
| API waiting on a held lock: session deleted / class lines changed / only a number changed / nothing changed | 404 / 409 / 200 / 200; nothing written on the first two |

The "not carried over" notice tests pass, and I read its code: a typed count sets it off only when the chosen type has no box for it. The API answers 200
after a number-only change, so its counts replace the other person's. That is how it is designed: it carries no version.
## Planted faults (scratch copies)
| Fault | Caught? |
|---|---|
| Stored event not added to the list | **yes**, 9 answers red |
| Link removed on purpose comes back (in the page; separately in the save) | **NO**, neither (finding 1) |
| Version read after the counts | **yes**, but only by the check that reads the source text; no behaviour check sees it (one server worker cannot) |
## `tools/denominations-selftest.php`, "F the page reports no PHP error"
**Not caused by committed code. It was another agent's half-finished work in the shared folder, and it is over.**
- Clean copy: 52 of 52, three runs. Shared folder now: 52 of 52, two runs.
- The failing run was at 15:13:25. The uncommitted `web/_apps/settings/index.php` (saved 15:12:41) already called `UkGovServices::lockedInGeneralEditor()`, but
  `web/_core/UkGovServices.php` was not created until 15:14:16. The settings page therefore stopped half-way with "class not found", and the error page
  tried to send headers after output had begun.
- Reproduced: the clean copy plus only that one uncommitted file gives 51 passed, 1 failed, with the same warnings.
- **For whoever commits the UK services work:** `settings/index.php` and `UkGovServices.php` must go in the same commit, or Admin, Settings breaks. Both are still
  uncommitted.
## Tests (fresh database each, PHP 8.3, MariaDB 10.11), all green
Recording 228, record 88, classes 112, access 41, denominations 52, denominations offers 36, record browser 20, label browser 19. All 112 audit scripts pass.
**Not checked:** MySQL, PHP 8.4 / 8.5. The refusals were driven over HTTP, not clicked in a browser.
Command: `SELFTEST_DB_NAME=selftest_... SELFTEST_WEB_PORT=... php tools/attendance-classes-recording-selftest.php`; my own cases used that file's helpers in a scratch script.
