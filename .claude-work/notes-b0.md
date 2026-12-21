# Notes for the coordinator: batch B0 (focus ring, accessibility audit, phone layout, photo clean-up, "coming up" strip)

Shared files I was told NOT to edit; the exact lines are below.

## RELEASE-NOTES.md, under `## Unreleased`

- The keyboard focus ring is now one clear 3px ring everywhere (buttons and tick boxes had none, or a faint one); the top bar keeps its own.
- Accessibility fixes found by the new checker: the language button's name now ends with the language it shows ("Change language: English"); the "Powered by" words, green buttons, grey help text and warning-coloured text are darker so they are easier to read; on phones the top bar's name and menu button and the breadcrumb links are 44px tall.
- Pictures uploaded to a noticeboard now have their hidden details (where the photo was taken, the phone) removed and are shrunk to 2000 pixels on the long side. The picture exactly as sent is kept privately and never shown. A GIF or video is stored as sent, and so is any picture this server cannot clean (the editor is told why).
- The Dashboard shows "Coming up on the noticeboard": the next three dated notices from boards the member may open.

## tools/run-all-selftests.sh

In the database list (beside `noticeboard-boards|…`, line ~286):

```
noticeboard-coming-up|tools/noticeboard-coming-up-selftest.php|selftest_nbsoon|
```

In the no-database list (beside `noticeboard-video|…`, line ~211):

```
image-clean|tools/image-clean-selftest.php|-|
```

In `EXTRA_SHELL` (beside `noticeboard-babel-browser|…`, line ~393):

```
a11y-audit|node tools/a11y-audit-selftest.mjs
```

## .github/workflows/portal-selftests.yml (steps)

Beside "Noticeboards: video links":

```yaml
      - name: "Noticeboards: picture clean-up (#1257, D-279)"
        if: ${{ !cancelled() }}
        run: php tools/image-clean-selftest.php
```

Beside the `noticeboard-boards` step (same shape as it):

```yaml
      - name: "Noticeboards: coming up on the Dashboard (#1257)"
        if: ${{ !cancelled() && steps.databases.outcome == 'success' }}
        env:
          MYSQL_CID: ${{ job.services.mysql.id }}
          SELFTEST_DB_NAME: selftest_nbsoon
        run: |
          docker exec -i -e MYSQL_PWD="$SELFTEST_DB_PASS" "$MYSQL_CID" mysql -uroot -h 127.0.0.1 --protocol=TCP -e "CREATE DATABASE selftest_nbsoon"
          docker exec -i -e MYSQL_PWD="$SELFTEST_DB_PASS" "$MYSQL_CID" mysql -uroot -h 127.0.0.1 --protocol=TCP selftest_nbsoon < web/_sql/full_schema.sql > /dev/null
          php tools/noticeboard-coming-up-selftest.php
```

Image test needs the `gd` and `exif` extensions in that job's `extensions:` list (it REFUSES without them, never skips). The accessibility checker's own test (it needs a Chromium-family browser; GitHub's Ubuntu image has `google-chrome`):

```yaml
      - name: "Accessibility audit: its own test (#1263 F23)"
        if: ${{ !cancelled() }}
        run: node tools/a11y-audit-selftest.mjs
```

## .github/workflows/pr-security.yml

No new audit script (`check_*.py`) was added, so nothing new to name there. The package refusal is a new line in `tools/package/check-package.py` (DENY list) with a planted case in `tools/package/package-selftest.sh` case T02 — already run by whatever runs that script. **The accessibility audit itself needs a stood-up portal** (a database and a sign-in), so it is NOT a pull-request step: run it as `VISUAL_AUDIT_A11Y=1 php tools/visual-audit.php` (the release audit; see DEV_NOTES text). If the owner wants it gating per pull request, that needs a job with MySQL: the `visual-audit.php` route is the way, in `portal-selftests.yml`, not `pr-security.yml`.

## DEV_NOTES.md (text)

**Accessibility audit and one pinned axe (#1263 F23/M23, D-279).** `tools/a11y-audit.mjs` runs axe (the free open-source checker) and a keyboard-only Tab walk over sign-in, dashboard, calendar, prayer form, announcements, account notifications, help index and the noticeboard (report-only until the noticeboard's own accessibility work, B5) — add `--event=ID` and `--door=URL` for an event page and the public door's `page.html`. ONE pinned axe-core 4.14.1 (`tools/vendor/axe-core/axe.min.js`, with its MPL licence) is kept for tests only; `check-package.py` refuses axe anywhere in a package (the `^tools/` rule already did; a new DENY entry covers a copy placed under the web folder, planted in T02). The audit REFUSES (exit 2) without axe (`AXE_PATH` or `--axe=`) or a browser (`BROWSER_PATH` or `--browser=`); it never reports "clean" without having run. `visual-audit.php` (and `layout-audit.mjs`) now find any Chromium-family browser (they were Edge-on-a-Mac only), accept `VISUAL_AUDIT_WIDTHS=360,390`, and `VISUAL_AUDIT_A11Y=1` runs the accessibility audit on the same stood-up portal and sign-in. Test: `tools/a11y-audit-selftest.mjs` (fixture pages, no portal; planted: ring check and trap check each switched off, caught). Three things it found in the portal and one in itself, worth keeping: **Bootstrap's `.btn:focus-visible { outline: 0 }` is (0,2,0) and beat the portal's single `:focus-visible` rule (0,1,0), so buttons and tick boxes had no ring (a faint shadow at best) — the ring rule now writes the pseudo-class three times (0,3,0); a rule is only "the one ring" if it wins.** A test process that serves its own fixture must not block on a synchronous child process (first selftest hung for ever). A date or time box takes several Tab presses to leave (day, month, year) — not a trap; and two different calendar cells sharing a class and a name are different stops (identity by document position). A control that slides in (the skip link, 0.15s) is measured mid-move: look again after the move before calling it covered. What it cannot do: judge reading order, whether a label makes sense, or screen-reader announcements; axe finds a third to a half of problems.

**Notice pictures (#1257 item 14, D-279).** `Portal\Core\ImageClean::persist()` is the ONE place an uploaded notice picture is stored: JPEG/PNG/WebP are re-drawn through GD (no hidden details carried over; a JPEG's orientation mark is applied first), scaled down to 2000px if larger (never up), alpha kept; the file exactly as sent goes to `_uploads/noticeboard-originals/<storedName>` (outside the web root, never reachable by `media.php`, deleted by `NoticeboardMedia`'s orphan clean-up with its picture); GIF, video, an animated WebP, a file over 40 million pixels, a server without GD or the WebP writer: stored as sent and the answer says why (`cleaned`, `resized`, `note` in the upload answer). The orphan clean-up deletes the original with its picture. Test: `tools/image-clean-selftest.php` (a hand-built JPEG with GPS and a make; premise checked first). Cannot show: the upload handler's request handling (is_uploaded_file) — `persist()` takes `$fromUpload=false` for tests; and the real "no GD" branch (a PHP without GD cannot make the test pictures). **Not covered: orientation marks 2, 4, 5 and 7 (mirrored forms) are applied by flip+rotate but only 6 is tested.** The pending-upload exposure (member pictures) is B4's.

**"Coming up on the noticeboard" (item 8).** `Portal\Core\NoticeboardComingUp::forMember()` returns the next three DATED notices of the boards the member may open (`NoticeboardBoards::seeableBy()`), ordinary boards only, through the one live rule (`NoticeboardSchedule::liveRows()` as a reader); a filler (fallback) notice and an undated one are never "coming up"; any failure returns an empty list, never breaking the Dashboard. The Dashboard prints it only where the Noticeboard app is on for the member. Its words for "when" come from `liveRows()` (12-hour clock until B1 makes noticeboard times follow `display.timeFormat`). Test: `tools/noticeboard-coming-up-selftest.php` (real MySQL; a filler on a board with nothing else live is the case that catches removing the filler test).

## Not run / limits (plain)

- The whole portal's colours changed slightly (success green, warning text, "Powered by", grey help text): a person should look at the Dashboard and a form in both themes; I looked at one phone screenshot only.
- Colour-blind palette (`data-portal-cb`) success/warning colours were not touched or measured.
- Dark theme contrast was not audited (only the light theme was run).
- The audit ran as an administrator on an empty portal at 1280px; an ordinary member, an event page and the public door page were not covered. 4 portal pages under `/admin/calendar/*` and `/account/webauthn` print a plain "Forbidden"/JSON answer to the audit's account (not layout; found, not changed).
- `check_outside_hosts_named.py` fails if the git-ignored local Bootstrap/Font Awesome copies are present (they contain strings like `bs.tab`): I removed my local copies after the run.
- Pre-existing, not mine: `check_no_deprecated_php_functions.py` fails on `tools/noticeboard-manage-pages-selftest.php:676 curl_close()` (another builder's file); `check_release_notes.py` fails until the lines above are added to RELEASE-NOTES.md.
