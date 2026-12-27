# Independent check, round 2: stay signed in, the fixes (13ed1d4..edb389f)

22 December 2026. Fresh Opus agent, built none of it. Codex has not reviewed it. Protected arm (authentication).
Only what CHANGED was judged. Run on a scratch copy of edb389f: MariaDB 10.11.14, real MySQL 8.0.46, PHP 8.3, real Chrome.
No code was changed; only this file was written.

## Verdict: READY

The fixes for round 1's findings 1, 2 and 3 work, and each is caught by a test when it is undone. I found no new way
into an account, no account change before a refusal, and nobody locked out for good. One fault should be fixed soon (A):
it signs nobody else in and loses nothing, but it spoils the feature on newer MariaDB when several tabs open together.

## Findings

**A. MEDIUM, fix soon. On MariaDB 11.6.2 and later, opening several tabs together signs in only some of them.**
`web/_core/RememberedSignIn.php`, `tryRestore()`: the plain `SELECT userID ... WHERE selector = ?` runs AFTER `begin_transaction()`.
- That first read fixes the transaction's view of the data. Newer MariaDB turns `innodb_snapshot_isolation` on by default
  (DEV_NOTES records it on for 12.3.3, a version the portal says it is tested on). With it on, the later `FOR UPDATE`
  does not return the newest row: it fails, because the row changed since the view was taken.
- The fault is caught and answered "unavailable": that tab shows the sign-in page and a line goes in the error log.
- Shown by: the race test with `SET SESSION innodb_snapshot_isolation=ON` in each worker: 1 tab restored, 7 `unavailable`,
  in both rounds. Without a held lock, 3 tabs over 20 ms: at least one tab refused in 37 of 40 tries.
- Read, not driven: a refused tab also starts an empty session, whose cookie can replace the good tab's. The member then
  sees the sign-in page until the 30-second loop guard ends; after that a reload signs them in again.
- NOT a false alarm: exactly one new cookie went out, no alarm, and the next visit restored normally.
- Fix (tried in a scratch copy, 12 of 12 with the setting on): move that look-up above `begin_transaction()`. Add the
  setting to the race test, where the server knows it, or no run on an older MariaDB will see this.

**B. LOW, make it an issue. The general Settings page still changes the backup settings without a fresh sign-in.**
`web/_apps/settings/save.php` has no fresh-sign-in ask and no lock on `backup.offsite.*` or `backup.schedule.*`, which are
ordinary rows there. A global administrator's kept session can therefore switch the schedule off, keep one backup, or change
the off-site destination, which `backup.php` and `offsite-backup.php` now refuse. Why low: the destination must be an rclone
remote already set up on the server. The release note's "you are now asked to sign in again" is untrue for that page.
Shown by: `grep -n "recentlyProved\|backup\." web/_apps/settings/save.php` finds nothing (read, not driven).

**C. LOW, test only. `remembered-sign-in-selftest.php` needs a fresh database.**
- Run twice on one database it stops with "Duplicate entry 'second'" (its made-up organisation stays behind).
- On MySQL 8.0.46, run AFTER the race test, its D23 fails (2 of 2 fresh databases); without the race test first it passes
  135 of 135 (3 of 3). I did not find out why. `run-all-selftests.sh` uses the order that passes.

**D. LOW, test only. Every run of section M leaves a Chrome running and its folder in /tmp.** `tools/stay-signed-in-selftest.php`
calls `proc_terminate()` on the driver the moment it prints RESULT, before the driver's own clean-up closes the browser.
Nine were running on this machine, two from my runs (which I stopped). Fix: let the driver exit first (`proc_close()`).

## The questions asked

**1. Can another website trigger a restore through the new header pair? No.** Measured in real Chrome, two sites, each with a worker:
- `fetch(..., {mode: 'navigate'})` throws a TypeError from the portal's page, the other site's page and the other site's
  worker; so does rebuilding a real page-opening request to point at the portal. No script can make the pair.
- A frame on another site arrived as `iframe` / `navigate` WITHOUT the SameSite=Lax cookie: refused twice over.
- A link or redirect from another site does restore, exactly as `document` did before. It only signs the browser's owner in
  as themselves. The other site cannot plant the cookie, so it cannot sign somebody in as somebody else.
- New but harmless: a frame inside the portal's OWN pages now restores, because the worker hides that it is a frame.
- Every other mode with `empty` is still refused (K20 to K26); the POST, `api/`, `cron/`, kiosk and `/logout` rules are unchanged.

**2. Are both ages read correctly under the lock? Yes, on MySQL and on MariaDB with its older default.** `FOR UPDATE` returns
the latest committed row, and the ages are worked out from that row. The race test passes 12 of 12 on MariaDB 10.11 and on
MySQL 8.0.46, with all eight tabs confirmed waiting. On newer MariaDB the read fails instead of answering wrongly: see A.

**3. Linking (D-289).**
- Nobody is locked out. An identity ALREADY linked passes and counts as a fresh sign-in (N13). A passkey-only or password
  member signs out and in; each records the proof. Somebody whose provider number changed is refused while signed in, but
  an ordinary sign-in still matches them by e-mail address.
- No way round it by a crafted callback: the stored `state` must match, and the callback asks again whatever the first gate said.
- Nothing is written before the refusal except its own log line. The account update and the link both come after it.
- "Test sign-in" gives nothing away. A leftover test only skips the FIRST gate. In the callback a live test ends without
  linking, a mismatched one ends as a failed test, and an expired one is dropped and meets the ordinary refusal.

**4. Backup actions.** (Read, except where the self-test drives them.)
- An administrator can still restore in an emergency: global administrators can sign in while the portal is shut down, and
  every way of signing in records the proof. After a whole restore everybody signs in again anyway, so putting kept rows
  back follows naturally.
- Known limit, not new: an administrator who is still signed in but can no longer sign in (password rows lost, or the
  provider down) cannot restore from the page. Restoring was already gated before these fixes.
- Not gated, and reasonable: snapshot now, check a snapshot, off-site "Run now", and the emergency page's copies. The one
  state-changing way round is B.
- Each refusal clears the action before any branch runs.

## My planted faults (each in its own copy)

| Fault | Caught? |
|---|---|
| Old header rule (`document` only) | YES: K19, M05, M06 red (229 of 232) |
| "Replaced how long ago" read in a separate statement | YES: 8 cookies, then the false alarm, on MariaDB AND MySQL |
| Linking refusal removed from the Google callback only | YES: N12 red, naming Google, "links 1" |

## Tests run

- `stay-signed-in-selftest.php` 232 of 232, with real Chrome and the worker installed.
- `remembered-sign-in-selftest.php` 135 of 135 and `remembered-sign-in-race-selftest.php` 12 of 12, on both engines.
- `two-step-selftest.php` 209 of 213: K56 to K59 fail, the same four recorded on this machine before the change. N11 to N14 pass.
- All 111 `tools/audit-checks/check_*.py` pass on the checked commit. (In the shared folder one was red, from somebody else's unfinished `Denominations.php`.)

**Not tested:** a real Microsoft, Google or passkey sign-in; a real MariaDB 11.6 or later (the setting was switched on in
10.11 instead); MySQL 8.4 or 9.7; Safari or Firefox; the emergency page by hand; the "expired test" path (read only).
