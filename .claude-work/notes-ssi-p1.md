# Stay signed in, package P1 (store and setting) — notes

Built: migration 506 + full_schema.sql (tblRememberedSignIn, setting auth.staySignedIn.days = 0), RememberedSignIn class,
Member limits entry (min 0, 0 = off; zeroIsLargest stays false), catalogue/eraser/merge/data-copy/export entries,
DbBackup::WHOLE_DATABASE_ONLY (seven names), nightly sweep step, en.php strings, runner + workflow wiring, release note.

Decisions/deviations from the plan
- The route `account/sign-out-others` is NOT in 506: check_route_targets fails on a route with no file. P3 adds its route
  (new migration 507 plus full_schema block) with its page.
- Auth.php: one small public read added, `Auth::accountMustChooseNewPassword()` (only Auth may name mustChangePasswordAt).
  No grant or sign-in code was touched.
- daysFor() reads the installation figure LIVE from the database (not the request snapshot), so tests and restores agree.
- D-289: groups that decide roles refuse issue() (own sentence) and a restore (row ended). wasRestored() / needsFreshSignIn() are
  separate from SelfServicePassword::recentlyProvedThemselves(); P3's pages should use the latter alone ("everybody").
- `check_sign_in_begins_session.py` is RED on purpose until P2 lists RememberedSignIn::startSessionFrom (7th grant/call site).
- gdpr-eraser-selftest fails here only for environment reasons (running as root; MariaDB has no performance_schema.data_lock_waits).
- Welsh strings not added (en only).
Not tested: startSessionFrom (exits), real HTTP, Maintenance::isActive refusal — P2/P4's HTTP test.
