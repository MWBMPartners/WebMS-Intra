# Stay signed in, package P4 notes (22 December 2026)

Built: tools/stay-signed-in-selftest.php (pinned EXPECTED; sections A-M plus 11 plants), tools/audit-checks/check_remembered_sign_in_one_place.py (+ --self-test, 11 plants), wiring (run-all-selftests.sh row on port 9905, portal-selftests.yml step and DB name selftest_stayin, pr-security.yml two steps), privacy page cookie text, four help pages, docs.

Fault found in P1-P3 and fixed: replay alarm message used flash_msg, never printed on the sign-in page. Now Auth::noteSignedOutBecauseCookieReplayed() + lang key auth.signed_out_replayed (en only; other languages fall back).

Not run: real Microsoft/Google/passkey, 30 days, two organisations over HTTP, whole restore/offboard/merge/dir-sync/emergency button over HTTP (version bump used), row lock with two processes, public door, MySQL, PHP 8.5.
Local run: MariaDB 10.11, PHP 8.3, Chrome headless (M01/M02 passed).
