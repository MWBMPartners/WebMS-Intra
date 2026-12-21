# Noticeboard batch B3 — lines for the files I was told not to edit

## RELEASE-NOTES.md (under "## Unreleased")
- Noticeboard: every dated notice has an "Add to calendar" button that gives the portal's own calendar file; opened notices show a details strip (when, where, calendar, and Edit/Remove for managers); there is a search box and "Today" / "This week" chips with day badges.
- Noticeboard: removing a notice now offers "Removed. Undo", and the manage page has a "Recently removed" list with "Put back" (30 days). A notice put back is never on the public website until ticked again.
- Noticeboard: the portal keeps daily totals of how often each notice is looked at (opened, public page, QR scan, event link, calendar file or PDF). No one is recorded; managers see rough figures; totals older than 13 months are deleted. Described on the privacy page.

## DEV_NOTES.md (technical lessons)
- Bundle hand-edits 38-43 (#1257, B3): 38 add to calendar (`host.icsUrl`, in-browser file only as the fallback), 39 undo after removal (`host.restorePoster`), 40 details strip, 41 search and Today / This week chips and day badges (`dayWord` from the server), 42 counting beacons (`host.count`), 43 `pictureGone`. All listed on line 1 of the bundle; `check_noticeboard_bundle_hooks.py` has a needle per edit and 81 self-test cases.
- `NoticeboardManage::restore()` returns an HTTP `status` for every refusal (404 not on this board, 409 already back / changed since / older than 30 days); `save.php` passes it on. Without it every refusal was a 422.
- `NoticeboardCounts` (one place): `bump()` never throws and caps at 4,294,967,295; `readerSees()` repeats the list's reader rule so a draft, removed notice, suggestion or other organisation's notice cannot be counted; `sweep()` works per organisation on its own day (13 months).
- Counting a QR scan: the foyer QR and the host's `qrUrl` carry `?via=qr`; `PublicDoor` counts `scan` for that and `page` otherwise, GET only. The PDF's own printed QR (NoticeFiles.php) does NOT carry the mark (not changed), so scans of that code count as page views.
- `api/qr.php` refuses data whose host differs from the request host (existing limit, unchanged).
- The 'Looked at' figures on the manage page are from `NoticeboardCounts::totalsFor()`; the member's list carries none.

## tools/run-all-selftests.sh (add)
    tools/noticeboard-counts-selftest.php      (needs a database; one worker)
Already present and extended: noticeboard-save-selftest.php (section O), public-door-selftest.php (NTC01-07), noticeboard-board-browser-selftest.mjs (section T).

## .github/workflows/pr-security.yml (add one hard gate, named individually)
    - name: Noticeboard counts anonymous (hard gate)
      run: python3 tools/audit-checks/check_noticeboard_counts_anonymous.py
    - name: Noticeboard counts anonymous self-test (hard gate)
      run: python3 tools/audit-checks/check_noticeboard_counts_anonymous.py --self-test
(and the counts selftest into portal-selftests.yml beside the other noticeboard tests).

## Files outside my brief that I DID edit (the checks required it)
- web/_core/api-spec.json: `restore` on api/noticeboard/save, `revision`/`restored`/`message` answers, `dayWord`/`pictureGone` on the notice, new path api/noticeboard/count (check_api_spec_matches_code failed without it).
- web/_core/data/settings-defaults.php (regenerated) and settings-labels.php ('count' verb): the new `api.noticeboard.count.enabled` switch.
- web/_apps/privacy/policy.php, web/_core/personal-data-catalogue.php, web/_apps/cron/_retention-sweep.php, web/_apps/admin/maintenance/retention.php (the sweep's sentence), web/_apps/help/noticeboard.php (the "Remove" bullet), tools/noticeboard-manage-pages-selftest.php (D5 now reads only the live half of the page; D8-D11 for Put back).

## Not run / limits
- `tools/noticeboard-ics-pdf-selftest.php` refuses here (no dompdf folder) and `tools/erasure-pages-selftest.php` fatals on `Dom\HTMLDocument` (PHP 8.3): both NOT run. The privacy paragraph sits outside the pinned "Retention policy" list on purpose.
- `public-door-selftest.php` stops at its first Dom\HTMLDocument section on this machine (PHP 8.3, no Dom\ classes), so sections after line ~2896 did not run; my NTC01-07 are before that.
- The PDF's own QR code has no `?via=qr`.
- No test with two simultaneous counts.
