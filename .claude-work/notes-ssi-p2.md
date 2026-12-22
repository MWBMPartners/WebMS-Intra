# Stay signed in, package P2 (signing in and out) — notes

Built: the "Stay signed in" tick on /login (drawn only when RememberedSignIn::offeredHere()); password (form field `stay_signed_in`),
Microsoft/Google (script adds `?stay=1`; `loginMS365()/loginGoogle()` store `oauth_stay` true OR false every time; callbacks take it out
right after `oauth_state` is cleared, before beginSessionFor), passkey (JSON `staySignedIn === true`, refused from a browser already signed in).
Two-factor: each gate writes `stay_after_code` / `stay_via` as its last lines; `2fa/verify.php` takes them out and issues only after the
code is accepted and `signInStillCurrentFor()` is true. One shared call, `Auth::staySignedInIfAsked()`, issues on every complete sign-in
(never while linking) and shows `RememberedSignIn::issue()`'s sentence as a flash. `Auth::beginSessionFor()` removes the restored markers and
calls `RememberedSignIn::forgetThisBrowser($db, $userId)` (a cookie of a DIFFERENT account is deleted). `Auth::logout()` forgets this browser.
`Auth::signInVersionOf()` added. `index.php` calls `RememberedSignIn::atStartOfRequest($mysqli)` once, after `Auth::ensureSession()`.
Switching an account OFF (admin/users/save.php, users/api/update.php) calls `Auth::endOtherSessionsOf()` in its transaction (also fixes
"off then on keeps old sessions"). `check_sign_in_begins_session.py` lists `RememberedSignIn::startSessionFrom` as 11th grant / 7th call site
(it was red before; its self-test's COPIED list needed the file too: 67/67).

No change to RememberedSignIn.php (P1's contract used as is). The restore rule for "a real page load" is P1's `isPageOpening()`:
Sec-Fetch-Dest must be `document`, or with no Sec-Fetch headers an Accept naming text/html.

Results: audit checks (sign-in-begins-session, 2fa-gate-order, one-password-writer, session-id-not-stored, table-name-comparisons,
inline-scripts, no-php-in-urls, site-aware-addresses, account-writes-guarded, personal-data-coverage) pass. Self-tests on MariaDB 10.11,
new vs the same tree before P2: two-step 205/4 failed both (K56-59, environment), sign-in-limits crashes at Q4 on both (GRANT denied to the test user)
with the same 168 passes, self-service-password 93/93, password-writer 56/56, i18n-member-language-http passes.
NOT verified: a real HTTP restore, the tick drawn with a period above 0, the Microsoft/Google link script in a browser, the passkey path,
issue-after-code, and whether a page opened through the service worker sends Sec-Fetch-Dest: document (P4's test and a real-browser check).
Welsh strings not added.
