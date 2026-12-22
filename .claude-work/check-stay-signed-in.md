# Independent check: stay signed in (P1 e3312c3, P2 516b481, P3 de0f546, P4 13ed1d4)

22 December 2026. Fresh Opus agent, built none of it. Codex has not reviewed it. Protected arm (authentication).
Everything was run on a scratch copy of 13ed1d4 (MariaDB 10.11, PHP 8.3.6, Chrome 158). No code was changed.

## Verdict: NOT READY

No way was found to become somebody else, skip the two-factor code, keep a kept browser after an ending, or read a secret.
Three things must be fixed first: the feature does not work in an ordinary browser over HTTPS (1), opening several
tabs can raise the "signed out everywhere" alarm on an honest member (2), and linking Microsoft or Google does not
ask for a fresh sign-in, which D-289 requires (3).

## Must fix

**1. REAL HARM (the feature does not work). A browser with the portal's service worker is never restored.**
`web/_core/RememberedSignIn.php`, `isPageOpening()` (the `$dest !== 'document'` test).
- Every signed-in page registers `/sw.js` (`templates/footer.php`). Its `networkFirst()` calls `fetch(request)` for page loads.
  Chrome then sends `Sec-Fetch-Dest: empty` with `Sec-Fetch-Mode: navigate`, not `document`.
- Scenario: a member ticks the box, sees any page (the worker installs), closes the browser and comes back next day. They get
  the sign-in page. The hourly "last used" date and the "cookie arrived" mark are never written either.
- Shown by: real Chrome against the real `sw.js`, twice. First page `dest=document mode=navigate`; the next page, with the
  worker in control, `dest=empty mode=navigate`. Then that header pair sent to the real portal in a copy of the self-test:
  "not restored, the secret not replaced".
- Workers need HTTPS or localhost, so every live site is affected. Safari and Firefox were not measured.
- The notes and the comment in `index.php` call this "UNVERIFIED"; plan section 8 required the check. M01/M02 pass because they
  use a brand-new browser profile, whose first visit has no worker.
- Fix: also accept `empty` when the mode is `navigate` (a script's own request cannot claim that mode). Add a browser check
  with the worker already installed. This makes 2 more frequent, so fix both together.

**2. REAL HARM (wrongly signed out everywhere). Tabs reopened together can lead to a false theft alarm.**
`web/_core/RememberedSignIn.php`, `tryRestore()`, the `$rotatedAgo` read.
- The first, unlocked SELECT fixes the transaction's view of the data. The row is then read `FOR UPDATE` (current), but
  "how long ago was it replaced" is a plain SELECT, so it answers from the OLD view. A second tab that waited for the lock sees
  yesterday's time, misses the 60-second allowance, and replaces the secret again. Several cookies go out and only one is good.
- If the good one is not the last to arrive, the member's next visit is judged "a copy": every session and kept browser
  ends, trusted devices are cancelled, and they are told they were signed out for safety.
- Shown by separate PHP processes, on a row last used yesterday:
  - three tabs held on the lock: 3 new cookies, 2 already dead; coming back with a dead one = `alarm` (4 of 4 runs);
  - no lock held, 8 tabs over 30 ms, 40 tries: more than one cookie in 33; 3 tabs over 20 ms: in 22 of 40;
  - answers then given a random 0-20 ms delay (my assumption), the last cookie to arrive kept: alarm at the next visit
    in 9 of 40 (8 tabs) and 14 of 40 (3 tabs).
- With the age read inside the `FOR UPDATE` statement: exactly one cookie in 80 of 80 tries, and no alarm in 40.
- Fix: `SELECT *, TIMESTAMPDIFF(SECOND, rotatedAtUtc, UTC_TIMESTAMP()) ... FOR UPDATE`; do the same for `$idleSeconds`.
- **E19/E20 pass on the broken code.** They use a brand-new row, where the stale answer is NULL, read as 0 = "just now".
  Ageing the row in E20 is NOT enough by itself: that run still passed 203 of 203, because its eight requests did not
  overlap closely enough. It needs separate processes held on the account's lock.

**3. DECISION NOT CARRIED OUT (low harm today). Linking Microsoft or Google asks for no fresh sign-in.**
`web/_core/Auth.php`, `callbackMS365()` and `callbackGoogle()`.
- D-289 names "linking another sign-in account". P3's commit says it is "left to P2"; P2 did not do it; P4 does not mention it.
- `grep -n recentlyProvedThemselves web/_core/Auth.php` finds comments only. The buttons are only greyed, so opening
  `/login/google` directly works in a kept or old session. `two-step-selftest.php` N06 shows a link being made after N03 has
  removed the proof from the session.
- Why low: D-208 refuses an identity unless it carries the member's own e-mail address, and such an identity could already
  sign in and be linked from the sign-in page. So it opens no new door today.
- Untrue because of it: the account page's notice ("You cannot change your ... linked sign-in accounts ... until you have"),
  and the comments in `SelfServicePassword` and `RememberedSignIn` that list linking as covered.
- Fix: plan section 4's rule in both callbacks, before any write (an identity ALREADY linked to them must still pass, or
  Microsoft/Google-only members could not prove themselves), with a test for each. Or ask the owner to amend D-289.

## Smaller findings (may become issues)

4. **Decision for the owner: other backup actions are not gated.** D-289 says "the backup pages". `backup.php` still allows
   deleting a snapshot, putting held rows back and the schedule, and `offsite-backup.php` allows changing where the
   whole database is sent, without a fresh sign-in. The plan listed only restore, import and download.
5. **Known limit, worth telling the owner.** An administrator's kept session can still set an e-mail address or password through
   Admin, Users (`admin/users/save.php` has no fresh-sign-in ask). Plan risk 4 accepts it; the help does not say so. Not driven.
6. **Large backup upload.** `backup-import.php` asks after the whole file has arrived, so an upload longer than five minutes is
   refused every time, and only then. The way round (put the file on the server, then unpack) exists; the page does not say so.
   Read, not driven.
7. **WORDING, untrue.** `MemberLimits.php` help: somebody whose group decides their roles "is never offered it". The tick IS
   drawn for them; it is turned down after they sign in.
8. **WORDING, misleading.** `help/my-account.php`: "Sign out everywhere else" ends "all the others (this browser stays signed
   in)". It also ends THIS browser's kept sign-in (`endAllFor()`), so it asks again once closed. The page's own message is right.
9. **WORDING.** A person with no active membership row is told "Your organisation does not allow staying signed in" although it
   may (`daysFor()` returns 0 for an empty list). Safe direction.
10. **NIT.** Neither the sign-in that ticked nor a same-person re-sign-in sets the session's row marker, so the "last used"
    date does not move during that first session. It matters only if one session outlives a short period.
11. **NIT.** Each sensitive change needs a sign-out, which deletes this browser's kept sign-in, so members must tick again every
    time. Nothing on the notice says so.
12. **NIT.** In `account/erasure-request.php` the "only administrator is told why" comment now sits above the wrong block.
    About a dozen `auth.stay_signed_in_*` / `auth.fresh_sign_in_*` strings in `en.php` are used by nothing.

## Checked and found sound (read in the code; "driven" = also run)

- Two-factor: issued only after the code; the wish is dropped with the session when a different person signs in; a row from
  before two-factor was switched on is refused (driven).
- Endings: password change, "sign out everywhere else", switched off then on, number moved, membership ended (driven). Reset,
  offboarding, merge, directory sync, emergency and whole restore all move the same number (read). Erasure deletes the rows.
- Not restored for: POST, `api/`, `cron/`, API keys, kiosk, half-finished sign-in, public door, `/logout`, closed portal.
- Off by default; strictest of the installation and every organisation, read live; unreadable = off.
- Group-role sign-ins are refused at the tick and again at every restore.
- Only a hash is stored; no secret, selector or label is logged. Cookie: HttpOnly, SameSite=Lax, path `/`, Secure on HTTPS by
  the same rule as the session cookie.
- "Sign out everywhere else" checks the form token; the passkey refusal returns the next token; addresses use `Site::url()`.
- Nobody is locked out for having no password: every ordinary sign-in route records the proof.

## Tests run

- `remembered-sign-in-selftest.php` 135 of 135. `stay-signed-in-selftest.php` 203 of 203.
- `two-step-selftest.php` 205 of 209: K56-K59 fail, the four P2 and P3 recorded on this machine before and after.
- Every `tools/audit-checks/check_*.py` exits 0; the new one-place guard's self-test passes (11 planted faults).
- My plants, each in its own copy, all CAUGHT by the HTTP test: fresh-sign-in ask removed from `unlink.php` (3 red);
  sign-in number comparison removed (5 red); raw secret stored (14 red).
- NOT caught by any test: findings 1, 2 and 3, all present in the shipped code.

**Not tested:** a real Microsoft, Google or passkey sign-in; MySQL; PHP 8.5; Safari or Firefox; two organisations over HTTP;
offboarding, merge, directory sync, emergency button and whole restore through their pages; 30 real days; the migration harness.
