# Stay signed in, package P3 (the pages) — notes

Built (D-289 overrides plan section 4): every sensitive action asks EVERYBODY for a sign-in within the last five minutes,
using `SelfServicePassword::recentlyProvedThemselves()` alone (not `RememberedSignIn::needsFreshSignIn`).
- Shared words: `SelfServicePassword::MSG_SENSITIVE_NEEDS_SIGN_IN`; shared notice `_core/templates/sign-in-again-notice.php`
  (sign-out link, the encryption-key page's pattern).
- Which proof counts: whatever recorded one at sign-in (password, Microsoft, Google, passkey all call `recordProof()` in
  Auth). So nobody is locked out for having no password: they sign out and in again the way they normally do. The proof is
  NOT spent by these actions (a passkey add is two requests, and a person may do two related things in five minutes);
  it only expires. The proof is a session fact, so the "second ask under the lock" has nothing different to read: handlers ask once,
  right before the write (e-mail: inside the transaction, after reading the stored address under FOR UPDATE).
- Pages gated (draw + handler): account/save (e-mail CHANGE only; name/phone/language unaffected), webauthn (JSON refusal carries
  the next `csrfToken`), webauthn-delete, unlink, delete + delete-confirm, 2fa/setup (new codes, switch on, and the key page),
  account/erasure-request, admin backup (restore_full, restore_table; rehearsal/check left ungated), backup-import, backup-download.
- New: `auth/account/sign-out-others.php` (+ migration 507 route, full_schema block): locks the account row, `endOtherSessionsOf()`,
  `RememberedSignIn::endAllFor()`, commit, `passwordChangeCommitted()`, `revokeAllTrustedDevices()`. Needs no fresh sign-in (it only makes the account safer).
  Account page gets a "Browsers that stay signed in" card (list + that button).

NOT DONE (outside my files): linking Microsoft/Google when the identity is not already theirs is enforced in the two callbacks in
`Auth.php` (P2's file). P3 only greys the two "Link" buttons without a fresh sign-in; the callbacks must refuse a linking
callback with no recent proof unless that identity is already linked to them.

Tests: sspwd 93/93; two-step 205/209 with the SAME 4 failures (K56-K59, MariaDB view trick) as on e3312c3; erasure-pages needs PHP 8.4
(`Dom\HTMLDocument`), not run; backup-page see report. No new test written (P4 drives the pages).
