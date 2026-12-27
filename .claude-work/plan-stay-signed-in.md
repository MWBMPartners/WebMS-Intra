# Plan: "Stay signed in" for a rolling 30 days (D-286)

Status: PLAN, 22 December 2026, written against `ce6adc3` on `feat/settings-delegation`. Nothing is built.
Arm: **protected (authentication)**. D-204 applies until the first install: three check rounds, real harm blocks.
Codex has not seen this.

## 1. The design in one page

- A tick on the sign-in page, drawn only when the period in force there is above 0. It ships as **0 = off**.
- When a ticked sign-in is COMPLETE (after the two-factor code), the browser gets a long random cookie. The database keeps only a hash.
- The PHP session stays as it is: a browser-lifetime cookie. When a page is opened with no session but with the cookie, the portal
  checks the row, starts a session through `Auth::beginSessionFor()`, swaps the cookie for a new one, and sends the browser to the same address.
- **The row carries the account's `signInVersion`.** Everything that ends sessions already moves that number, so it ends every
  remembered browser too, with no new code on those pages. This is the most important choice in the plan.
- A session started this way is marked "restored" and never counts as a fresh sign-in.

## 2. What is there today (commands run on 22 December 2026)

| Fact | Command | Answer |
|---|---|---|
| Who ends sessions | `grep -rnE "endOtherSessionsOf\|endEverySession" web --include=*.php` | password change, reset, admin sets password, offboarding, merge, DirectorySync, sign-everyone-out, force-new-passwords (tick), emergency button, whole restore. All move `signInVersion` |
| Who grants a sign-in | `python3 tools/audit-checks/check_sign_in_begins_session.py` | "all 10 grants ... 6 call sites". A restore becomes the 7th call site |
| Two-factor gates | `python3 tools/audit-checks/check_2fa_gate_order.py` | "all 4 two-factor gates take the sign-in away first" |
| Session cookie | `sed -n 559,650p web/_core/Auth.php` | lifetime 0, HttpOnly, SameSite=Lax, Secure when the request is HTTPS |
| A model to follow | `sed -n 4700,4865p web/_core/Auth.php` | `tblTrustedDevices` / cookie `portal_td`: random 32 bytes, SHA-256 stored. It never rotates and is not tied to `signInVersion` |
| Fresh sign-in proof is asked by | `grep -rnE "recentlyProvedThemselves\|SelfServicePassword::" web/_apps` | add a password, merge accounts, encryption key. Nothing else |
| NOT asking for it | `grep -cE 'password_verify\|recentlyProved\|SelfServicePassword' web/_apps/auth/account/{webauthn,webauthn-delete,unlink,delete,save}.php web/_apps/auth/2fa/setup.php web/_apps/admin/maintenance/backup.php` | **0 in every one**. See section 4 |
| Switching an account OFF | `grep -rnE "UPDATE .?tblUsers.? " web/_apps web/_core` with row 1 | `admin/users/save.php` (unless a password is also set) and `users/api/update.php` do **not** move `signInVersion`. Off then on again would revive a cookie. Must be fixed here |
| A page only for this | `sed -n 25,130p web/_core/MemberLimits.php` | Admin, Settings, Member limits already stores a number per organisation, held to the installation's, judged under a lock. **Reuse it** |
| One-table restore | `sed -n 526,545p web/_core/DbBackup.php` | `WHOLE_DATABASE_ONLY` has six tables; neither trusted devices nor this one |
| Next migration | `ls web/_sql \| tail -5` | newest is 505, so **506** |

## 3. Decisions, with reasons

**3.1 The setting.** One key, `auth.staySignedIn.days`, whole number 0 to 30, default 0. 0 = off.
One number, not a switch plus a number: 0 is the smallest value here, so the ordinary rule `min(organisation, installation)` is right
(this is NOT #668's "zero means for ever"; pass `$zeroIsLargest = false`). Hard maximum 30 in code. An organisation with no number follows the
installation; it may choose fewer days or 0, never more. Only a global administrator changes the installation's figure.
Written only on **Member limits** (add an entry to `MemberLimits::all()` and `KEYS`), so the page, the lock, the refusal and the
general-editor refusal come for free. The page's words "cannot be switched off" and `min` = 1 are for the others; this entry has `min` = 0,
and prints "Off" for 0. When the installation says 0 the refusal must read "The installation has not allowed this", not "at most 0".

**3.2 Whose period applies.** At the sign-in page nobody is known, so the tick follows the organisation of that address
(`SettingLimit::effective()`). When it is issued, and again at EVERY restore, the period is the SMALLEST of the installation's and every
organisation the member actively belongs to (active membership, active organisation: the `OutsideServices` rule). Unreadable = 0 = refuse.
So lowering or switching off takes effect at the next restore, with no clean-up job. If the member's own organisations say no after the tick
was drawn, sign them in normally and say "Your organisation does not allow staying signed in, so this browser will ask again."

**3.3 The cookie.** Name `portal_ss`; value `<selector>.<secret>`: 32 hex characters (random 16 bytes) + `.` + 64 hex (random 32 bytes).
The selector finds the row; the secret proves it. HttpOnly, `Secure` by the same rule as the session cookie, path `/`, no domain.
**SameSite=Lax, not Strict**: Strict would not be sent when a member follows a link from an e-mail, the commonest way in.
Anything that is not text of exactly that shape is ignored before any query (a request may send a list).
Stored: SHA-256 of the secret (it is 256 random bits, so a slow password hash adds nothing). Compared with `hash_equals()`.

**3.4 The table** `tblRememberedSignIn` (InnoDB, `utf8mb4_general_ci`, one row per remembered browser):

| Column | Meaning |
|---|---|
| `rememberedID` INT AUTO_INCREMENT | key |
| `userID` INT NOT NULL, FK `tblUsers` ON DELETE CASCADE, indexed | whose |
| `selector` CHAR(32) NOT NULL UNIQUE | finds the row; no empty part, so the key binds (#487) |
| `secretHash` CHAR(64) NOT NULL | the current secret |
| `previousHash` CHAR(64) NULL, `rotatedAtUtc` DATETIME NULL | the secret last ACCEPTED before it (see 3.7), and when it was replaced |
| `confirmedAtUtc` DATETIME NULL | when the browser first sent the CURRENT secret back; NULL = we do not know that it arrived |
| `signInVersion` BIGINT NOT NULL | the account's number at the sign-in (match `tblUsers.signInVersion`'s exact type) |
| `twoStepPassed` TINYINT(1) NOT NULL | did that sign-in pass, or be excused by a trusted device, a two-factor code |
| `via` VARCHAR(10) NOT NULL | password, microsoft, google, passkey |
| `browserLabel` VARCHAR(60) NULL | "Firefox on Windows", from a short fixed list, never the raw text |
| `createdAtUtc`, `lastUsedAtUtc` DATETIME NOT NULL | moments in UTC, from `UTC_TIMESTAMP()`. Say so in the column comments |

**No network address and no full browser text**: neither is needed, and `createdIP` would add a retention duty. No `expiresAt`: expiry is
`lastUsedAtUtc` + the period in force NOW, so there is one truth. No "revoked" mark: an ended row is deleted.
At most **10 per member**; issuing an eleventh deletes the one used longest ago, under the account row's lock.

**3.5 When a restore is tried.** In `web/public_html/index.php`, on the line after `Auth::ensureSession()`, by ONE call,
`RememberedSignIn::atStartOfRequest($mysqli)`. That is after the public door has answered, so a door request never reaches it. Only when ALL hold:
- GET, and a person opening a page: `Sec-Fetch-Dest: document`, or, where a browser sends no `Sec-Fetch-*`, an `Accept` naming `text/html`.
  So pictures, polls, `api/`, `cron/` and the service worker neither restore nor extend it: an open tab polling is not "a visit".
- No `Authorization` header (API keys are untouched).
- The session names nobody: no `user_id`, no `2fa_user_id` (somebody is part-way through signing in), no `kiosk_user_id`; and the address is not `assets/kiosk*`.
- `Maintenance::isActive()` is false. This covers the emergency shutdown both ways: the button moves every number, the `.offline` file cannot, so the refusal here is
  what closes it. The cookie is left alone, so members are still remembered when the portal reopens. An administrator types their password during an upgrade: accepted.

A POST is not restored: its form token died with the session, so it would be refused anyway. No worse than today.

**3.6 The restore**, in one transaction. Lock the ACCOUNT row first, then the token row (the order a merge and a password change use, so no deadlock):
1. Find the row by selector (unlocked) to learn the account. None: clear the cookie, stay signed out, record nothing.
2. `SELECT ... FROM tblUsers ... FOR UPDATE`, then the token row `FOR UPDATE`, read again.
3. Refuse and delete the row when: the account is off or missing; `signInVersion` differs **or cannot be read** (migration 270 missing: fail closed here, unlike a session);
   the period is 0 or has passed; `twoStepPassed` = 0 and the account now needs two-factor; or any password row of theirs has `mustChangePasswordAt` set and `via` = password.
4. Judge the secret (3.7), rotate, set `lastUsedAtUtc`, commit.
5. `Auth::beginSessionFor($userId, <that number>)`, then `user_id`, `user_name`, `user_email`, `Auth::initSessionSite()`, and the markers
   `restored_sign_in` = true, `remembered_id`, `remembered_touched_at`. **Never `recordProof()`.** The language is asked again on the next line of `index.php` as for any sign-in.
6. Send the new cookie, `Cache-Control: no-store, private`, and a 302 to the same address through `Auth::safeRedirectUrl()`.

**Why the redirect**: with organisations told apart by the session, `Site::preDetect()` has already decided "nobody" before a session exists, and
`SiteGate::enforce()` stops a request worked out for somebody else (`sed -n 160,175p web/_core/SiteGate.php`). A second request starts right in every mode, and one path is easier to prove.
**No endless loop**: the redirect also sets a 30-second cookie `portal_sr`. If a request needing a restore arrives with it, the browser is not keeping its session
cookie, so the page is answered signed out. After the redirect every ordinary gate still runs: SiteGate, D-241 two-step for administrators, the test-copy gate.

**3.7 Rotation, and a copied cookie.** A new secret at every restore. A browser reopening eight tabs sends the same old cookie eight times, and a phone can lose the answer that carried
the new one. The textbook rule "an old token means theft" would sign honest people out. So, for a known selector:

| Secret sent | Meaning | Answer |
|---|---|---|
| current | normal | restore, rotate (`confirmedAtUtc` back to NULL) |
| previous, replaced under 60 seconds ago | another tab of the same browser | restore, **no** new cookie |
| previous, older than 60 s, `confirmedAtUtc` NULL | the answer was lost on the way | restore, rotate again |
| previous, older than 60 s, `confirmedAtUtc` set | two holders | **alarm** |
| anything else | a copy that has fallen behind (or a guess) | **alarm** |

**Two details the whole table rests on.** (a) The request after the redirect carries the new cookie, so a session marker makes THAT request fill `confirmedAtUtc`. Leave it to the hourly write and a thief and
the owner could take turns for ever with no alarm. (b) `previousHash` is the secret just PRESENTED, not the one being replaced. They differ only on the "lost" line, and there the replaced one must fall out of the row, so that whoever holds it raises the alarm.
Write it as a pure function of facts (`verdict(array $facts): string`) so the table is tested without a clock.
**Alarm**: delete all that member's rows, call `Auth::endOtherSessionsOf()` (which also ends the thief's open session: deleting rows alone would not), cancel their trusted
devices, commit, clear the cookie, write one activity record, and show the sign-in page with "For safety you were signed out everywhere. Sign in again, and change your password if this was not you."
It happens once: the rows are gone, so the old cookie is then simply unknown.
**What it cannot do**, to be written in the class: a copy used inside the 60 seconds looks like a second tab; a thief is only noticed when both holders have used it.
**No rate limit and no lockout for guesses**: the selector has 128 random bits and the secret 256. Counting failures would let one bad cookie lock out a whole office's address. One indexed look-up each.

**3.8 "Every visit starts the 30 days again".** A restore writes `lastUsedAtUtc`. While a session is alive a page view writes it, and re-sends the same cookie with a new end date, **at most once an hour**
(from the session's own marker, so no query in between). Once a day would make the 30 days up to a day short; every view is a write for nothing. If that UPDATE (matched on id and `signInVersion`)
changes no row, forget the marker and clear the cookie; the open session is left to its own rules.

**3.9 Which sign-ins offer it: password, Microsoft, Google and passkey.** The choice is about the browser, not the method, and a tick working for one button out of four would mislead. An invitation has no
sign-in page, so no. How the wish travels, never through a session key that could pass to another person:
- Password: a form field. Passkey: `staySignedIn` in the posted JSON (accept only `true`).
- Microsoft, Google: the page's script adds `?stay=1` to the two links; `loginMS365()` / `loginGoogle()` store `oauth_stay` beside `oauth_state`, written true OR false every time. The callback takes it out where it clears `oauth_state`,
  BEFORE `beginSessionFor()`. Do **not** add it to `SESSION_KEYS_KEPT_FOR_A_DIFFERENT_PERSON`: somebody who ticked and gave up would hand their tick to the next person. With scripts off the tick covers the password only.
- Two-factor: each gate writes `stay_after_code` (true or false) and `stay_via` as its LAST lines, after the `unset()`; `verify.php` takes both out and issues only after the code is accepted and `Auth::signInStillCurrentFor()` says yes.
- Never while linking (`linkingFor() !== 0`), during a "Test sign-in", or through "Add a password".
- **Microsoft and Google where groups decide things.** Roles and the "must be in this group" rule are read only at a real sign-in (`SsoGroupRoles.php`: "It sees the groups only at the moment somebody signs in"), so a remembered browser would keep a role
  for months. Default: do not issue for `via` microsoft/google when any organisation of theirs has group roles on or the group rule is in force; say why. Question 1 below.

**3.10 Signing out, and somebody else at the browser.** `Auth::logout()` deletes this browser's row and clears the cookie, also when no session is left. `Auth::beginSessionFor()` deletes the row named by the incoming cookie when it belongs to a
DIFFERENT account; otherwise, when the second person's browser closes, the first would come back. The same person proving who they are keeps theirs. `beginSessionFor()` also removes the three markers, and only the restore sets them again.

**3.11 What ends it, and how**

| Event | How |
|---|---|
| Password changed, reset, set by an administrator; sign everybody out; offboarded; merged; directory sync; emergency button; whole restore | `signInVersion` moves. No new code. The browser that changed the password stays signed in until closed, then must sign in and tick again (D-286: "at once") |
| Account switched off on the Users page or by the API | **New**: both call `Auth::endOtherSessionsOf()` inside their transaction when the switch goes 1 to 0 |
| Everybody made to choose a new password, "sign out" not ticked | step 3 refuses while the mark stands |
| Two-factor switched on later | `twoStepPassed` = 0 is refused |
| Erased | rows deleted by the eraser; the account is off as well |
| Removed from one organisation | period re-worked; SiteGate refuses that organisation as today |

**3.12 Backups.** The table is in a whole backup like any other: a hash of 256 random bits opens nothing. After a whole restore every row is dead, because `endEverySessionAfterRestore()` moves the number after the tables are back.
A ONE-table restore would revive a browser that had signed out, so add the table to `DbBackup::WHOLE_DATABASE_ONLY` (seven names; proof 26 pins the list) and NOT to `CASCADE_RESCUE`.

**3.13 Before the upgrade has run.** Files arrive first. No setting row means default 0, so no tick; no table (error 1146) means "off", quietly. Any other database fault while restoring: roll back, log fixed words, carry on signed out. A failed restore must never be an error page. A failed issue must never undo the sign-in.

**3.14 Records.** `RememberedSignInStarted`, `...Used`, `...Ended`, `...Replayed`: fixed words, the row's number, the account in `userID`. Never the cookie, the selector, a hash or the browser label.

**3.15 Personal data.** Catalogue: `erase`, columns `userID`, `browserLabel`. Data copy: label, how signed in, first and last used; never selector or hashes. Merge: `SIGN_IN_DROPPED`. Reports: forbidden table.
Nightly clear-out: rows not used for 30 days (the hard maximum), so the catalogue's period is true.

**3.16 The account page: build the small version.** One card, "Browsers that stay signed in": label, first used, last used, "this browser". One button, **"Sign out everywhere else"**, which posts to `account/sign-out-others`
(`endOtherSessionsOf()` in a transaction, then `passwordChangeCommitted()`, and trusted devices cancelled). It also ends open sessions, which a per-browser "remove" could not, so no per-browser button. Without this, somebody with a lost phone could only change their password.

**3.17 Shared computers.** Beside the tick: "Only on a device that is yours. Do not tick this on a shared computer." Off by default every time; never remembered.

## 4. Fresh sign-in for sensitive actions

`RememberedSignIn::needsFreshSignIn(int $userId): bool` is true when the session is marked restored AND `SelfServicePassword::recentlyProvedThemselves()` is false. An ordinary session answers false, so **nothing changes for people who never tick**.

| Action | Today | Change |
|---|---|---|
| Add a password, merge accounts, encryption key | needs the proof | none; a restore never records one |
| Change password, switch two-factor off | asks for the current password | none |
| Add or remove a passkey; set up two-factor or make new codes; unlink; change the e-mail address; delete my account and ask for erasure | signed in is enough | refuse a restored session |
| Link Microsoft or Google | signed in is enough | in both callbacks: linking, restored, no recent proof, and this identity NOT already linked to them: refuse before any write. An identity already linked is how they prove themselves, so let it through |
| Restore, import or download a backup | signed in is enough | refuse a restored session |

The refusal: "You were kept signed in on this browser. For this change, please sign out and sign in again." with the sign-out link, the pattern `encryption-key.php` uses. Draw the page so, and refuse in the handler too. A JSON answer must still carry the next form token (#1134).

## 5. Contract between the packages (fix this first; every builder codes to it)

```php
final class RememberedSignIn {
  const DAYS_KEY = 'auth.staySignedIn.days'; const DAYS_DEFAULT = 0; const DAYS_HARD_MAX = 30;
  const MAX_PER_MEMBER = 10; const SAME_BROWSER_SECONDS = 60; const TOUCH_EVERY_SECONDS = 3600;
  static function offeredHere(): bool;                        // draw the tick?
  static function daysFor(\mysqli $db, int $userId): int;     // 0 = no; unreadable = 0
  static function issue(\mysqli $db, int $userId, string $via, bool $twoStepPassed): string; // '' = done, else a sentence to show
  static function atStartOfRequest(\mysqli $db): void;        // restore or extend; may redirect and exit
  static function verdict(array $facts): string;              // the table in 3.7
  static function forgetThisBrowser(\mysqli $db, ?int $unlessOwnedBy = null): void;
  static function endAllFor(\mysqli $db, int $userId): int;
  static function wasRestored(): bool;
  static function needsFreshSignIn(int $userId): bool;
  static function browsersOf(\mysqli $db, int $userId): array;
  static function sweep(\mysqli $db, bool $reallyDelete): int;
}
// Auth gains: public static function signInVersionOf(\mysqli $db, int $userId): ?int   (wraps accountVersion())
```
`issue()` stores the SESSION's own sign-in number, not a newly read one, so a password changed during a slow sign-in leaves a dead row.

## 6. Packages (no file appears twice)

**P1, the store and the setting.** New `web/_sql/506_stay_signed_in.sql` (table, setting row 0, route `account/sign-out-others` protected, its own mark; safe twice) and the same in `web/_sql/full_schema.sql`;
new `web/_core/RememberedSignIn.php`; `web/_core/MemberLimits.php`; `web/_apps/admin/settings/member-limits/{index,save}.php`; `web/_core/data/settings-{schema,labels,defaults}.php`; `web/_core/{personal-data-catalogue,GdprEraser,DataKinds,AccountMerge,ReportRegistry,DbBackup}.php`;
`web/_apps/auth/account/data-export.php`; `web/_apps/cron/_retention-sweep.php`; `web/_lang/{en,cy}.php` (every string of P2 and P3 too);
pins in `tools/{backup-restore,backup-page,gdpr-eraser,gdpr-coverage,settings-schema,settings-locks}-selftest.php`.

**P2, signing in and out.** `web/_core/Auth.php`; `web/public_html/index.php`; `web/_apps/auth/login/{index,webauthn}.php`; `web/_apps/auth/2fa/verify.php`; `web/_apps/admin/users/save.php`; `web/_apps/users/api/update.php`;
`tools/audit-checks/check_sign_in_begins_session.py` (one grant and one call site: `RememberedSignIn::atStartOfRequest`, "begin").

**P3, the pages.** `web/_apps/auth/account/{index,save,webauthn,webauthn-delete,unlink,delete,delete-confirm}.php`; new `web/_apps/auth/account/sign-out-others.php`; `web/_apps/auth/2fa/setup.php`; `web/_apps/account/erasure-request.php`; `web/_apps/admin/maintenance/{backup,backup-import,backup-download}.php`.
`delete-confirm.php` files an ordinary erasure request for the signed-in person (its own header), so it is refused in the handler like the others.

**P4, tests, gate and words.** New `tools/stay-signed-in-selftest.php`; new `tools/audit-checks/check_remembered_sign_in_one_place.py`; `.github/workflows/{portal-selftests,pr-security}.yml`; `tools/run-all-selftests.sh`; `web/_apps/privacy/index.php` (its cookie list says what cookies are set, so it must name this one);
`web/_apps/help/{signing-in,my-account,admin-sign-in,admin-settings}.php`; `RELEASE-NOTES.md`, `CHANGELOG.md`, `FEATURES.md`, `DEV_NOTES.md`, `.claude/CLAUDE.md`, `.OpenAI/CONTEXT.md`, `.claude/HANDOFF.md`.

Order: P1 first. P2 and P3 may then run side by side. P4 last, since its test drives the finished pages. No package is releasable alone; commit all four before merging. Open the issue before building.

## 7. Existing guards

- `check_sign_in_begins_session.py`: must learn the 7th call site (P2). **It should go RED before that edit; if it does not, stop and find out why.**
- `check_2fa_gate_order.py`: no change, and it must stay green. It reads 25 lines after each `2fa_user_id` write, so the new lines go after `login_redirect`.
- `check_one_password_writer.py`, `check_session_id_not_stored.py`: no change. The latter lists who may use the whole session: the new class must touch named entries only.
- `Logger` needs nothing: its fingerprint is of the session id, and a restore gets a new one. Do not add the markers to `sessionFacts()` or `SESSION_KEYS_SAFE_TO_KEEP_OFFLINE`.
- `check_account_merge_columns.py`, `check_personal_data_coverage.py`, `check_limit_settings_capped.py`, `check_account_writes_guarded.py`: run them; the first two fail until P1's entries exist. Add the table to the last one's list only if an administrator's page ever writes it.
- **New hard gate** (presence and order only, D-065; PHP's tokeniser, with `--self-test`): only `RememberedSignIn.php` names the table's writes or the cookie (stated exceptions: eraser, merge, export, clear-out); `atStartOfRequest(` is called exactly once, in `index.php`, after `Auth::ensureSession()`; `recordProof(` is not called in the class.

## 8. Test plan (`tools/stay-signed-in-selftest.php`, real HTTP, real database)

Copy the pattern of `two-step-selftest.php` (scratch copy, stand-in for Microsoft/Google). "Browser closed" = drop the session cookie, keep the other. Time: move `lastUsedAtUtc` / `rotatedAtUtc` back in the row.
Every refusal needs its twin where only that one fact differs and the sign-in WORKS.

- **A. Off and on.** Shipped state draws no tick and a posted tick does nothing; installation 30 draws it; organisation 7 under 30 is stored, 31 and "above the installation" are refused; installation back to 0 stops a cookie issued before.
- **B. The basic promise.** Tick, close, open a deep address: signed in, at that address, new session id, new cookie. No tick: signed out. The table and the log hold neither the cookie nor the secret.
- **C. Rolling.** 29 days idle works and starts again; 31 does not; a view in a live session moves the date after an hour, not before; a poll, a picture and an API call do not.
- **D. Two-factor.** Password alone issues nothing; after the code it does; a restore asks no code; a row from before two-factor was switched on is refused.
- **E. Copied cookie.** Every line of the table in 3.7, both holders tried first; the alarm ends the OTHER browser's open session; two holders taking turns are caught by the second turn. Eight real simultaneous requests with one cookie (several server processes) all get in and none raises the alarm.
- **F. Every ending in 3.11**, pressed on the real page, each beside a second member who stays remembered. Off then on again. Whole restore from a snapshot holding live rows; one-table restore refused.
- **G. Fresh sign-in.** Each row of section 4 refused in a restored session and allowed straight after a real one. After a restore the session holds no proof.
- **H. Other people.** B signs in where A's cookie waits: A does not come back. A tick abandoned at Google does not reach the next person. Sign-out ends only this browser.
- **I. Organisations.** Path and session ways of telling them apart: right organisation after a restore, chooser for two; strictest of two applies.
- **J. Closed and half-upgraded.** Maintenance and `.offline`: not restored, cookie kept, works after reopening. No table: sign-in and every page still work. Session cookie refused by the browser: no loop.
- **K. Bad input.** `portal_ss[]=x`, too long, wrong shape, unknown selector: signed out, no error row. A public-door request with the cookie gets no session and no cookie.
- **L. Privacy.** Erasure, merge, data copy, nightly clear-out (30 days old goes, 29 stays).

**Planted faults, each proved applied, each red on its own check:** version compare removed; `isActive` read removed; period judged at issue only; `twoStepPassed` ignored; `confirmedAtUtc` never filled, and `previousHash` taken from the replaced secret (E, taking turns); 60-second allowance removed (E, eight tabs) and made endless (E, replay); alarm deletes rows but leaves the number;
`recordProof()` added to the restore; the wish kept in the session across people; issue moved above the two-factor gate; different-person clean-up removed from `beginSessionFor()`; the two "switched off" hooks removed, one at a time; row lock removed (needs two processes); loop guard removed.

Also run: two-step, sign-in-limits, self-service-password, site-modes, backup-restore, backup-page, gdpr-eraser, gdpr-coverage, account-merge, data-copy, settings-locks, settings-schema, member-limits' own cover in rota-swaps, privacy-page, help-pages, every audit script, and the migration harness.
**One real-browser check**: a page opened through the installed service worker really sends `Sec-Fetch-Dest: document` and follows the redirect. This has not been measured and 3.5 rests on it.
**This machine**: PHP is 8.3.6 and Docker is not running (`php -v`, `docker ps`); earlier packages used a local MariaDB. Sections needing PHP 8.4's `Dom\HTMLDocument` cannot run here: say so, and rely on GitHub for them.
No test can use a real Microsoft or Google sign-in, wait 30 days, or judge a real phone.

## 9. Risks

1. **A stolen laptop or phone is a stolen sign-in**, for as long as it is used monthly. That is what the feature means; hence off by default, the card in 3.16 and section 4.
2. A false alarm signs an honest member out everywhere once. Kept rare by 3.7; two devices sharing one copied browser profile will meet it.
3. Somebody disabled at Microsoft or Google stays in until the portal hears of it (directory sync, or an administrator).
4. A restored session gives an administrator every page not in section 4. D-241 still demands two-factor where it is on.
5. `Auth.php` and `index.php` run on every request; a mistake there is a mistake everywhere. The early return must cost nothing when there is no cookie.
6. A portal reached over plain HTTP would send the cookie readable, exactly as the session cookie today, but for longer. Say so in the administrators' help.

## 10. Questions for the owner (the build carries on with the recommended answer)

1. Where Microsoft or Google groups decide roles or who may sign in, should those sign-ins be refused "stay signed in"? **Recommended: yes**, because groups are only read at a real sign-in.
2. Once the installation switches it on, does every organisation get it unless it says no? **Recommended: yes**, the same as every other member limit.
3. Section 4 makes seven actions stricter only for people who were kept signed in. D-286 says the portal "already" asks for a fresh sign-in to add a sign-in method; **for passkeys, linking and two-factor it does not**. Tighten those for everybody as well? **Recommended: a separate change.**
4. Should an alarm also e-mail the member? **Recommended: later**, as its own issue.

## 11. Found, not part of this (each needs an issue)

- An account switched off and on again keeps its old open sessions. P2 fixes this as a side effect; say so in the change log.
- `tblTrustedDevices` can be restored on its own, which would bring back cancelled trusted devices.
- Adding a passkey, linking an account, changing the e-mail address and setting up two-factor ask only for a signed-in session (question 3).
- "Sign everybody out" and an administrator setting a password do not cancel trusted devices (`grep -rn revokeAllTrustedDevices web/_apps` finds change-password and reset only; offboarding has its own statement).

## 12. Brief for the independent check (Opus, a fresh agent; authentication)

Read D-286, this plan, then the code. Work on a scratch copy. Try to:
1. Get in without the code, with an account switched off, after a password change, after each line of 3.11, or with a period of 0.
2. Do any section 4 action in a restored session, page by page and by posting directly.
3. Have two holders of one cookie for a day with no alarm outside the stated limits; then make an honest browser raise one (tabs, lost answer, back button, slow phone).
4. Become somebody else: shared browser, abandoned Google sign-in, linking, passkey, two-factor half done, kiosk, merge.
5. Restore on a request that must not: POST, `api/`, `cron/`, door, `/logout`, maintenance, `.offline`; and find a redirect loop or a redirect to another site.
6. Find the cookie, selector, hash or label in the database, log, error table, data copy, a page or an address.
7. Break it with the migration not run, 270 not run, and a database fault half-way; nobody may be shown an error page or lose an ordinary sign-in.
8. Re-run the planted faults, add five of your own, and say which checks cannot fail. Say what you did not test. Check every sentence shown to a person or written in a comment for truth.
