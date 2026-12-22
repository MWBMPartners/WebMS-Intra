# Notes — batch 2, "Keep what was typed" (#1263 M13, M27, A20; D-273, D-277)

Arm: PROTECTED (private prayer words, a visitor's name and e-mail). No migration.

## Release note (for RELEASE-NOTES.md, under "## Unreleased")
- If the prayer request form, or the event suggestion form, sends you back with a message, what you typed is now still there. Signed-in members also get a saved draft on the announcement editor, the prayer request form and Manage Events: it is kept (locked) in your browser, offered back after an accidental close, and erased when you sign out. Forms that hold unsaved changes now ask before you leave the page.

## What was built
- `web/_core/FormKeep.php`: refusal keep (`keep/take/forget`, plus `keepNow/takeNow/forgetNow` on the live session) and `draftKey()/draftKeyNow()`.
  Forms allowed: `prayer` (members only) and `suggest-event` (visitors too). Fifteen-minute use-by, once only, same organisation and account.
- `web/public_html/assets/js/portal-form-keep.js` (loaded by `footer.php`): AES-GCM drafts in localStorage keyed by `<meta name="portal-draft-key">`
  (`header.php`; present but EMPTY for a visitor or kiosk, which makes the script erase every draft; absent on pages that draw their own head, which changes nothing).
  Attributes: `data-portal-draft="<name>"` (draft), `data-portal-warn-unsaved` (A20 warning), `data-portal-draft-skip` (leave a box out).
  **For the noticeboard builder (its M12): put `data-portal-warn-unsaved` on the editor forms; do not write a second warning script.** Do NOT put `data-portal-draft` on anything not in D-277.
- Pages: `prayer-requests/submit.php`, `save.php`; `calendar/submit.php`, `submit-save.php` (kept refusals, every `?err=` path and the token refusal); `announcements/manage.php`, `calendar/manage/index.php` (attributes only: draft names `announcement-<id>`, `event-<id>`, `event-new`).
- `Auth::logout()`'s page script erases drafts too.
- Also edited, outside the plan's list: `tools/audit-checks/check_session_id_not_stored.py` (one entry: FormKeep.php may use the whole session four times, all forwards to the array methods).
- Tests: `tools/form-keep-selftest.php` (50 checks; needs a `selftest_*` database; port 9671), `tools/form-keep-browser-selftest.mjs` (30 checks; real Chrome; `CHROME_NO_SANDBOX=1` or running as root adds `--no-sandbox`).
- Workflow wiring to add (I may not edit workflows): `portal-selftests.yml` step `php tools/form-keep-selftest.php`; a browser step `node tools/form-keep-browser-selftest.mjs` where `csrf-carriers-selftest.mjs` runs.

## Plants (each turned its named check red and was reverted byte-identically)
PHP: `take()` not deleting (A04, A08, C14, C23); account check removed (A05, A11); kiosk refusal removed (A24, B06); prayer handler not keeping on a missing box (C11, C12); header printing no key (B05, C02, C05).
Browser: empty-key erase removed (D1, D2); sign-out erase removed (E1); secret-name filter narrowed (B2); warning always on (I1, I3); draft not erased on send (F1); warning ignoring "being sent" (I4); sweep of another session's drafts switched off (C3).
Not planted / not caught: the expiry test in the restore path is a second guard behind the sweep's expiry test, so removing only one of them changes nothing (both would have to go; H3 catches both gone).

## Limits, plainly
- Refused words sit in the server's session file for up to 15 minutes (until the session ends if sooner), readable by anybody with the server's session folder.
- A refusal for a bad form token keeps the words too, so a forged post from another website can put text into the member's next blank form; they must still press Send.
- The draft key is printed in the page: a script running inside the page (a cross-site-scripting fault) could read key and draft. The lock protects a draft left on a disk or a shared computer.
- A draft is erased when the form is SENT, so a save the server then refuses loses the browser draft. The prayer form and the two event forms keep their own words on the server for that case; the announcement editor does too (`announcement_draft`).
- Without a secure page (crypto.subtle) NOTHING is stored, never plain text.
- Not covered by a test: a real kiosk session over HTTP (class and header text only); a visitor's event suggestion over HTTP (the form is members-only until an anti-robot provider is set up) — the visitor path is proved on the class only; drafts on a page with its own `<head>` (they never get the key tag, so neither write nor erase).
- Sign-out routes: the sign-out button, the sign-out page, an empty-key page and (for any other session end) the next sign-in's different key all erase; a session that simply expires leaves an unreadable draft until any page of a later session loads (then erased) or seven days.
