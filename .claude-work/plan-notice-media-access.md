# Plan: notice pictures and videos follow the board's audience, plus a share link (D-285, #1257)

Status: plan only, nothing built. Branch `feat/settings-delegation`. Written 22 December 2026 from a read-only look.
Every claim below quotes the command that established it (run from the repository root unless it says `web/`).

## 1. What happens today

- `web/_apps/noticeboard/media.php` (135 lines) serves `?f=<32 hex>.<ext>` to anybody once three things hold: the
  name's shape, a row in `tblNoticeboardUploads`, and the file on disk. It does NOT check the organisation of the
  request against the upload's `siteID`, and it sends `Cache-Control: public, max-age=31536000, immutable`
  (`sed -n 1,135p web/_apps/noticeboard/media.php`). Only a `isPending = 1` file is held back, to its sender and the
  board's managers, through `NoticeboardSuggestions::mayReadPending()`.
- The route is unprotected: `grep -n "noticeboard/media" web/_sql/full_schema.sql` → `('noticeboard/media', 'noticeboard/media.php', 0)`.
- **How an upload is tied to a notice.** There is no join table. The full address is written into
  `tblNoticeboardPosters.mediaUrl` (and sometimes `thumbUrl`) when the upload is made
  (`grep -n "mediaUrl\|thumbUrl" web/_sql/full_schema.sql` → only those two columns; `upload.php:227` and
  `NoticeboardSuggestions.php:665` build `Site::url('noticeboard/media') . '?f=' . …`). `tblNoticeboardUploads.posterID`
  is stamped with ONE notice by `NoticeboardMedia::linkToPoster()`, but the address text can sit on more than one
  notice (save, restore, copy), which is why `PublicDoor::media()` and `NoticeboardMedia::cleanupOrphans()` both
  re-check every notice's `mediaUrl`/`thumbUrl` with `NoticeboardMedia::extractStoredName()`
  (`sed -n 1172,1235p web/_core/PublicDoor.php`). So: **one upload may be referenced by several notices, all in one
  organisation; a notice is on exactly one board (`boardID`, NULL = the default board).**
- No foyer-slide, draft or "kept original" table holds a stored name: drafts and suggestions are ordinary rows of
  `tblNoticeboardPosters` (`isDraft`, `suggestState`), the foyer reads that table (`NoticeboardFoyer::posters()`), and
  the private original beside a cleaned picture is a file path from `ImageClean::originalPathFor()`, never served.
- Event-sent notices point at `/assets/uploads/calendar/…`, not at this handler (`sed -n 468,485p web/_core/NoticeboardEvents.php`).

## 2. Every surface that shows one of these files, and what each needs

`grep -rn "noticeboard/media" web --include=*.php --include=*.js -l` plus reading each:

| Surface | Who fetches | Needs |
|---|---|---|
| Board page, combined board, manage pages, suggestions page (`manage/suggestions.php:81`), editor preview after upload | a signed-in browser, same site, so the session cookie goes with the `<img>`/`<video>` | nothing: judged from the session |
| Foyer screen (`foyer.php:168-201`) | a signed-out screen | a credential in the address (below) |
| Public website / page.html / door / test-copy doors | `PublicDoor` rewrites every own upload to the DOOR's own `media/{file}` address and judges it by the website rule (`PublicDoor.php:1111-1122`, `media()`) | nothing; untouched |
| One-page PDF (`NoticeFiles::pictureFor()`) | the server reads the file and embeds a `data:` address | nothing |
| `.ics` file | no picture in it | nothing |
| Dashboard "coming up" strip | `grep -n "mediaUrl\|image\|thumb" web/_core/NoticeboardComingUp.php` → nothing | nothing |
| Alert e-mails | `grep -n "mediaUrl\|image\|img" web/_core/NoticeboardAlerts.php` → nothing | nothing |

So the only surface that must change what it writes is the foyer. **The board script (the generated bundle) does not
change at all**: it shows the `image` address `api/list.php` hands it, and a member's browser carries the cookie. No
hand edit 48 is needed.

## 3. The rule: who may fetch a file (ONE method, `NoticeboardMedia::mayServe()`)

Put the whole decision in one public method in `web/_core/NoticeboardMedia.php`, taking FACTS
(`$db, int $siteId, string $stored, int $viewerId, ?string $token`) and answering bool. `media.php` asks it and keeps
nothing of its own; the test asks it too. Order:

1. The upload row must be THIS organisation's (`siteID = Site::id()`; new, closes a cross-organisation read).
2. `isPending = 1`: the existing `NoticeboardSuggestions::mayReadPending()` and nothing else. **A share link or a
   foyer link never opens a pending file.**
3. A `token` in the address (48 lower-case hex) that is EITHER a notice's share token OR the foyer token:
   - share: a notice of this organisation, `isDeleted = 0`, whose `mediaShareToken` equals it, and whose own
     `mediaUrl` or `thumbUrl` names this file (`extractStoredName()` exact match, as `PublicDoor::media()` does).
   - foyer: `NoticeboardFoyer::boardForToken()` gives the organisation and board, which must be this upload's, and the
     file must be named by a notice in `NoticeboardFoyer::posters($db, $siteId, $board)` — the ONE rule for what that
     screen shows, reused rather than copied.
   - a token that matches neither falls through to step 4 (a member with a dead link still sees what they may see).
4. The signed-in viewer (`NoticeboardBoards::sessionViewerId()`): the file is served when ANY notice of this
   organisation naming it (candidates: the row's `posterID`, plus `mediaUrl`/`thumbUrl LIKE CONCAT('%f=', ?, '%')`
   inside `siteID = ?`, each then confirmed with `extractStoredName()`) passes:
   - `NoticeboardBoards::mayEditNotices()` on its board (managers see drafts, removed notices within the 30 days, and
     archived boards); or
   - `NoticeboardBoards::maySee()` on its board (`boardOfNotice()`), the board not archived, and the notice passes
     the same reader conditions `NoticeboardBoards::readerWhere()` gives (not a draft, inside show-from/until) and
     `isDeleted = 0`; or
   - the notice's `suggestedByID` is the viewer (a member's own returned suggestion).
   A combined board needs no extra branch: `aggregateWhere()` only carries notices whose own board's audience is
   `members`, so anybody who can open a combined board can already `maySee()` the source board
   (`sed -n 518,540p web/_core/NoticeboardBoards.php`).
5. A file no notice names yet (staged in the editor): its uploader (`createdByID`), or anybody who
   `NoticeboardBoards::mayManageBoards()`.
6. Before migration 496 (`NoticeboardBoards::ready()` false): any member of the organisation (`Site::isOwnOrganisation()`),
   because there is only the one members' board.

Anything else: the same 404 an unknown file gets, so a refusal never says a file exists.

**Why the token is one parameter called `token`:** `Logger::withoutJobToken()` blanks only parameters in
`TOKEN_PARAMETERS = ['key', 'token']` (`grep -n "TOKEN_PARAMETERS" web/_core/Logger.php`) before an address reaches
the error log, alert e-mail or outside error service. The foyer page uses `token` for the same reason
(`sed -n 8,14p web/_apps/noticeboard/foyer.php`). Any other name would put the secret in logs.

## 4. The share link

- **Column:** `tblNoticeboardPosters.mediaShareToken CHAR(48) DEFAULT NULL` with `UNIQUE KEY uq_poster_mediashare`.
  NULL = switched off. 48 hex from `bin2hex(random_bytes(24))`, the foyer token's shape (`full_schema.sql` foyer
  table). Looked up by the unique key, then `hash_equals()`.
- **Stored plain, not hashed. Reason:** a manager must be able to open the notice page and copy the same link again;
  with only a hash the page could show it once and every later visit would have to mint a new one, breaking the link
  already given out. It opens a non-personal picture only, the foyer token (which opens far more) is stored plain
  already, and anybody who can read the database can read the files anyway. Say this in the column comment.
- **Address:** `PortalAddress::forPage('noticeboard/media?f=<file>&token=<t>', $siteId)` — a full address that works
  in an e-mail. For a video notice with an own-upload picture, the same token also opens its `thumbUrl` file.
- **Switching on and off:** a small form on `manage/notice.php` (the per-notice page), posting to `manage/act.php` with
  `do=mediashareon` / `do=mediashareoff`; a new `NoticeboardManage::setMediaShare()` does it inside `inBoard()`
  (level `edit`, the board's lock, `mayEditNotices()` asked again — #647). Offered only when the notice's
  `mediaType` is `image` or `video` AND `extractStoredName(mediaUrl)` is one of ours. On: mint a token (a new one
  each time it is switched on; switching off and on again kills the old link). Off: set NULL. Show the address
  with a Copy button (the page's nonce, `data-` hooks, no `onclick`), and the sentence "Anyone with this link can see
  this notice's picture or video, even if they are not in the board's audience. Switch it off to stop the link
  working."
- **Removing a notice switches its link off** (`NoticeboardManage::remove()` adds `mediaShareToken = NULL` to its
  UPDATE, `sed -n 596,640p web/_core/NoticeboardManage.php` shows the one UPDATE); putting it back does not switch it
  on again. A save that changes the notice's picture keeps the token, and the old file is then no longer named by
  the notice, so the link opens the new picture only.
- **The bundle's own save path** (`api/save.php`) never writes the column, so a board-script save cannot switch it.
- **Activity log, numbers only (D-138):** `Logger::activity('NoticeboardNoticeChanged', 'Notice #N on board #B: picture share link switched on.' / '… off.', $userId)`. Never the token or file name.
- **View counts:** none added. `tblNoticeboardCounts.kind` is an ENUM of five kinds; adding a "share" kind is not
  asked for and would be a schema change of its own.

## 5. Headers, logs, erasure, backups, merge

- **Cache:** every answer that is not a pending file now depends on who asks, so send
  `Cache-Control: private, no-store` for all of them (judged at each fetch, as D-285 says; a public cache or a
  year-long browser cache would keep serving after a link is switched off or a person leaves). Cost: boards
  re-download pictures; `ByteRange` sends no ETag (`grep -n "ETag" web/_core/ByteRange.php` → it says none is
  sent), so a later improvement could add one. Add `Referrer-Policy: no-referrer` so a token in the address is not
  passed on.
- **Erasure / data copy / catalogue:** the token is not about a person. `personal-data-catalogue.php:2198` lists only
  `createdByID, updatedByID, suggestedByID` for this table and GdprEraser anonymises those three
  (`grep -n "tblNoticeboardPosters" web/_core/GdprEraser.php`). No change. Run `check_personal_data_coverage.py` to
  confirm the new name is not taken as contact-shaped.
- **AccountMerge:** `BY_TREATMENT` covers account-number columns only (`grep -n "tblNoticeboardPosters" web/_core/AccountMerge.php`); not one. No change; run `check_account_merge_columns.py`.
- **Backup and restore:** a whole restore brings back the snapshot's tokens, so a link switched off after the
  snapshot works again after a restore. Same as the foyer token today. State it on the Backup help line the builder
  finds (grep "foyer" in `web/_apps/help/`), not silently. Not an owner question: D-285 needs the link CAN be
  switched off, which stays true.
- **Before migration 505 has run:** `mayServe()` asks once (`SHOW COLUMNS … LIKE 'mediaShareToken'`, cached per
  request) and skips the share branch; the audience and foyer branches need nothing new. The manage page hides the
  control and says "after the database upgrade".

## 6. Migration 505 and the install script

- `web/_sql/505_noticeboard_media_share.sql`: the `information_schema.COLUMNS` + `PREPARE` shape of 503 (no
  `IF NOT EXISTS` on a column; `sed -n 10,20p web/_sql/503_noticeboard_foyer_slides_notice_files.sql`), then the same
  for the unique key via `information_schema.STATISTICS`, then the `tblMigrations` mark. No route change: the route
  stays unprotected on purpose because a share link and the foyer are signed out.
- `full_schema.sql`: the column and key inside `tblNoticeboardPosters`' CREATE TABLE, and a
  `-- ── from 505_… ──` section with the mark after 504's (`grep -n "504_noticeboard_counts" web/_sql/full_schema.sql` → 13620/13638).
- Check: `check_reserved_words_quoted.py`, `check_schema_seed_parity.py` (read its output, not only its exit code),
  migration harness phase 2 (fresh install equals upgrade) where Docker exists.

## 7. Risks

- **The worst one: pictures vanish for people who should see them.** Mitigation: section 4 of the rule (managers
  see everything on their boards), section 5 (staged uploads), step 6 (pre-496), and HTTP tests for each surface.
- Signed-out QR scans: QR codes point at the door's notice page (`PublicDoor::noticeAddressFor`), whose media is the
  door's own address, so they keep working; but anybody who copied a raw `/noticeboard/media?f=` address for a
  members-only board loses it. Intended (D-285). Say it in RELEASE-NOTES.
- Old e-mails or pages outside the portal that embedded a raw media address stop showing the picture unless the
  notice is on the public door (use the door address) or a share link is made.
- Cost per fetch: up to a few queries plus a `LIKE` scan within one organisation's notices (as `PublicDoor::media()`
  already does with `LIMIT 1000`). Foyer: one `posters()` read per file. Acceptable; note it.
- Comments that become untrue and must change in the same package: `media.php` header ("Deliberately PUBLIC"),
  `PublicDoor.php:136`, `PublicWebsite.php:392`, `upload.php:32`, the `tblNoticeboardUploads.storedName` comment's
  "the ONLY value media.php will ever serve" stays true.

Existing tests that assert the old behaviour and MUST change (`grep -rn "noticeboard/media" tools`):
- `tools/noticeboard-b4-fixes-selftest.php` M8 ("an approved picture is open to a signed-out visitor" → now 404, and
  200 with the share link).
- `tools/uploads-and-media-selftest.php` section N (fetches an uploaded video signed out with `$useJar = false`,
  lines 810-821) → fetch signed in as the uploader, or attach it to a notice and use its share link.
- `tools/public-door-selftest.php`, `noticeboard-b6-selftest.php`, `noticeboard-suggest-selftest.php` call
  `PublicDoor::media()` or read page text: run them, expect no change.

## 8. Packages (disjoint files; build in this order)

**P1 — the rule and the schema (Sonnet).** `web/_sql/505_noticeboard_media_share.sql` (new),
`web/_sql/full_schema.sql`, `web/_core/NoticeboardMedia.php` (`mayServe()`, `shareTokenOf()`, `shareAddress()`,
`hasShareColumn()`), `web/_core/NoticeboardManage.php` (`setMediaShare()`, `remove()` clears the token),
`web/_apps/noticeboard/media.php` (asks `mayServe()`, site check, new headers, header comment rewritten).

**P2 — the surfaces (Sonnet, after P1).** `web/_apps/noticeboard/foyer.php` (append `&token=<the screen's token>` to an
own-upload `mediaUrl`/`thumbUrl` only, via `extractStoredName()`), `web/_apps/noticeboard/manage/notice.php` (the card),
`web/_apps/noticeboard/manage/act.php` (the two actions, form token, drawn marker), comment fixes in
`web/_core/PublicDoor.php`, `web/_core/PublicWebsite.php`, `web/_apps/noticeboard/api/upload.php`, and the help line.

**P3 — tests (Sonnet).** New `tools/noticeboard-media-access-selftest.php` (real MySQL + built-in server, the
`noticeboard-b4-fixes-selftest.php` harness pattern); edits to `tools/noticeboard-b4-fixes-selftest.php` and
`tools/uploads-and-media-selftest.php`; wire the new test into `.github/workflows/portal-selftests.yml` and
`tools/run-all-selftests.sh` (both already list the b4 test: `grep -ln noticeboard-b4-fixes-selftest .github/workflows/* tools/run-all-selftests.sh`).

Shared documents (`CHANGELOG.md`, `FEATURES.md`, `DEV_NOTES.md`, `RELEASE-NOTES.md` "## Unreleased", one CLAUDE.md
bullet and its `.OpenAI/CONTEXT.md` mirror): the commissioning session, from notes each builder leaves in its evidence folder.

## 9. Test plan (driven over HTTP, D-065)

World: two organisations; in A, boards `members`, `managers`, `roles(r1)`, an archived board, a combined board; a
member, a role holder, a board manager, an administrator, a member of B, a signed-out visitor; files on a live
notice of each board, a draft, a removed notice, a notice outside its show dates, a staged upload, a pending
suggestion file, a foyer link for the members board and one for the managers board.

Each fetch reads status AND `Cache-Control` (must be `private, no-store` on every 200 except none):
- members board file: member 200, signed out 404, member of B 404 (asked at B's address and at A's).
- managers board file: member 404, manager 200; roles board: role holder 200, plain member 404, manager 200.
- combined board: a shared notice's file opens for a member who opens only the combined board.
- draft / out-of-date / removed: member 404, manager 200; suggester 200 on their own returned notice.
- staged upload: uploader 200, other member 404, administrator 200.
- share link: signed out 200 with `&token=`; same token on a DIFFERENT file 404; switched off → 404 at once;
  switched on again → old token 404, new 200; notice removed → 404; pending file + share token → 404.
- foyer: members-board foyer page lists the image address with `token=` and that address answers 200 signed out;
  the same token on a managers-board file 404; replacing the foyer link → old address 404.
- manage page: a manager presses "switch on" (real form post with the page's form token), the page shows the link,
  the activity row names only numbers (read back from `tblActivityLogs`), a non-manager's post is refused and
  changes nothing, a post without the form token is refused.
- before 505: drop the column in a scratch copy → audience rule still answers, the manage control is hidden.

**Plants, each proved red then put back byte-identical:** (1) `mayServe()` returns true at the top; (2) the site
check removed; (3) the `maySee()` branch replaced by "any member"; (4) the share branch not checking the file is the
notice's own; (5) `setMediaShare(off)` leaving the token; (6) `remove()` not clearing it; (7) `public, immutable`
header put back; (8) foyer appending no token (foyer check goes red); (9) pending branch skipped when a token is present.

## 10. Brief for the independent check (Opus, D-186; protected arm under D-204 — wrongful access)

"Read D-285, then `NoticeboardMedia::mayServe()`, `media.php`, `foyer.php`, `manage/notice.php`, `manage/act.php`,
`NoticeboardManage::setMediaShare()`/`remove()`, migration 505 and the new test. Try to fetch a file you should not:
another organisation's (by its address and by yours), a managers board's as a member, a pending file with a share
or foyer token, a removed notice's, a file named by two notices on different boards, a token copied from one notice
onto another's file, a token in a differently named parameter. Try to make a member lose a picture they should see
(combined board, default board with NULL `boardID`, pre-496, staged upload). Check every 200 is `private, no-store`,
the token never reaches a log line (`Logger::withoutJobToken`), the activity text is numbers only, the migration runs
twice cleanly and equals the install script, and each plant in the commit message really goes red. Report real harm
only as blocking."
