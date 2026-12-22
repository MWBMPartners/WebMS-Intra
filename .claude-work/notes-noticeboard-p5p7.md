# Noticeboards #1257 — packages P5, P6, P7 (notes for the commissioning session)

Lines I was told NOT to edit myself. Add them when this is merged.

## RELEASE-NOTES.md, under "## Unreleased"
- Noticeboards: each board can now be put on its own website or foyer screen (a "Put this board on a website or screen" button gives the lines to paste and the board's own foyer link), a board can have its own colours (checked for readability), and administrators can make a combined board that shows the notices other boards have chosen to share.

## tools/run-all-selftests.sh
Add `tools/noticeboard-colours-selftest.php` (no database, no arguments; 55 checks).

## .github/workflows/portal-selftests.yml
Add a step running `php tools/noticeboard-colours-selftest.php` (no database needed). `check_noticeboard_bundle_hooks.py` is already wired; its self-test now has 33 cases.

## DEV_NOTES.md — "Noticeboards: door, foyer, colours, combined boards (#1257 P5-P7)"
- **Door per board.** `posters.json?board=N`, `page.html?board=N`, `door.js data-board="N"`. No board = the default board. `NoticeboardBoards::forDoor()` is the ONE judge: not this organisation's, archived, not on the door, not a members board, not a number — all the same `notFound()`. `PublicWebsite::posterWhere($alias,$today,$live,$boardOnDoor)` adds "the notice's own board is a members board, on the door, not archived" ONLY when `ready()`; used by `PublicDoor::posters()`/`media()`, `NoticeboardFoyer::posters()` and `NoticeboardSchedule::publicTodayIds()`. A combined board that is on the door shows a shared notice only if the notice's own board passes too.
- **Foyer per board.** `tblNoticeboardFoyer` rows are per board (`boardKey`, 0 = default). `NoticeboardFoyer::boardForToken()` refuses a link whose board has left the door or been narrowed. Foyer "every notice" mode asks `NoticeboardBoards::membersBoardSql()` (members board, not archived) — the coordinator's HIGH finding from the P3/P4 check.
- **Coordinator finding fixes (P3/P4 check, HIGH).** `setWebsite()` refuses to tick a notice of a non-members board (under the lock, switching OFF stays allowed); `updateSettings()` re-asks `PublicWebsite::mayPublish()` inside the transaction. Tests: section I of `noticeboard-boards-selftest.php`, each planted red then restored. The other findings (stale Save in `act.php`, reorder indexes, `curl_close` in the manage test) were NOT touched — a fixer is to do them.
- **Colours.** `Portal\Core\NoticeboardColours` is the ONE place: strict `^#[0-9a-f]{6}$` on save AND on every read (`chosen()`), `judge()` refuses <3:1 and needs a tick for 3:1–4.5:1 (heading, text, accent each against the wall; unchosen = today's). No brand-colour fallback (the "use my organisation's colour" button only fills the accent box). The eight poster colours are NOT adjustable (no column). Door accent is used only if it reads >=3:1 on white and on near-black; `PublicDoor::pageCss()` adds it and the page's CSP hash is of the CSS actually sent.
- **Bundle hand-edits 26 and 27** (`noticeboard.noeval.js`, listed on line 1): 26 = `hostColour(key, usual)` re-checks each colour; wall, chip and values come through it; 27 = template draws title, subtitle and the Add button with `{{ headColour }}`, `{{ textColour }}`, `{{ accentColour }}`/`{{ accentOn }}`. Defaults equal today's exactly. `check_noticeboard_bundle_hooks.py` pins both (7 new plants).
- **Format version NOT bumped:** `board:{name,accent}` in `posters.json` is additive and optional.
- **Combined boards (P7).** Made by `mayManageBoards` (`new.php` kind radio); sources chosen on the settings page; stop-sharing-everything is `NoticeboardManage::stopSharingAll()` (manager of that board, `do=stopsharing` in `act.php`). Saving on a combined board is 422; share links of a shared notice point at its own board (`NoticeboardBoards::noticeRoute()`).
- **Migration 499** adds the route `noticeboard/manage/share`.

## Not run here (be exact)
- `public-door-selftest.php` sections from "V" on need PHP 8.4's `Dom\HTMLDocument`; this machine has PHP 8.3, so it stops at line ~2790 (everything before — gate, C, new PB section — passes).
- `noticeboard-board-browser-selftest.mjs` (new section K) and the other browser tests: `node --check` only; no browser/page libraries here. I also fixed its `hostFromRealPage()` so the PHP echoes added by P3 (`$boardCategories`, `$boardId`) and by P6 (`colours`) no longer leave a syntax error; this was checked by running the function and `node --check` of its output. Section K's chip-finder is a guess about the markup and may need one adjustment on first real run.
- The share page's script-line / frame-line card (door ON, public address approved) is not driven: it needs an approved public address; only the "door off" and "board off the door" states are. The Copy button is not driven.
- Nothing was run against MySQL 8.x; MariaDB 10.11 only.
