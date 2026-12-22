# Notes, UX medium batch 1 (member shell: F13-F20, M22 toast)

## For RELEASE-NOTES.md ("## Unreleased")
- Anybody whose device asks for less movement now gets no smooth scrolling or animation, including in the guided tour.
- Dashboard tiles say in one plain line what each app is for; new members (first 30 days) get a welcome card they can hide in their browser; a member with no apps is told so and who to ask.
- The "page not found" and "access denied" pages now offer Go back, the Help centre and "Finding things".
- The sign-in page has "Trouble signing in?"; the Help centre can be searched; the account menu names whose menu it is and links Notification preferences; the account page has an "On this page" list.
- Pop-up messages announce good news politely and only problems urgently.

## Notes
- sw.js CACHE_VERSION portal-v4 -> portal-v5 (portal.css/portal.js are pre-cached).
- New test tools/member-shell-selftest.php (28 checks, real HTTP, default port 9664). Needs a workflow line in portal-selftests.yml with its own port, e.g. SELFTEST_WEB_PORT 9664.
- The account page's jump list is built from the headings actually drawn (output buffer + `id="acc-..."`), so a hidden card never leaves a dead link. A card heading added later needs an `acc-` id (check F20d).
- Welcome card: "Hide this" is localStorage only ('portal-welcome-hidden'); nothing stored server-side, so nothing for an erasure to reach. Window = tblUserSites.joinedAt within 30 days, active membership, this organisation.
- Plan correction: kids.php already had a description (reworded). 29 app descriptions made plainer; `description` in the registry is also read elsewhere (admin Apps page), wording only changed.
- Plants (all caught, reverted byte-identical): delete reduced-motion block -> F13a; drop tile description attribute -> F14b; ignore ?q -> F18b/F18c; remove an account card id -> F20d.
- Static clauses only for reduced motion, Go back and Hide (no browser here).
- Audit-check failures seen in the tree are other builders' uncommitted work: check_account_merge_columns, check_backup_column_types, check_no_new_role_gates (NoticeboardBoards), check_session_id_not_stored (calendar submit files).
- Not run: Dom\HTMLDocument sections; page-head etc. passed.
