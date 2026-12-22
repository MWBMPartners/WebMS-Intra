# Noticeboard B6 — notes for the commissioning session

## RELEASE-NOTES.md (under "## Unreleased")
- Managers deciding on a member's suggested notice that carries an uploaded video now see a "Hidden details in this video" box: where it was filmed (as latitude and longitude, no map is drawn), when, the phone's make and model, and its length. When a place is found, a warning says approving makes it public, and the manager must tick "I understand the filming location will be public" before the portal will approve it.

## tools/run-all-selftests.sh and the workflow (you add; not edited by me)
- `tools/video-metadata-selftest.php` — no database, no arguments (44 checks).
- `tools/noticeboard-b6-selftest.php` — needs `SELFTEST_DB_NAME=selftest_b6` and a loaded schema, like the b4 test (39 checks, own web server on a port from 9870).

## DEV_NOTES.md (suggested lines)
- B6 (#1257, D-283): `Portal\Core\VideoMetadata::read()` is the ONE reader of a video file's hidden details (MP4/MOV only; WebM and others answer `readable` false and the page says "none were read", never "none exist"). It seeks over top-level atoms and reads only `moov` (max 4 MiB), with depth/atom/size bounds, and never throws. Nothing is stored: `NoticeboardSuggestions::hiddenDetailsOf()` reads the pending file when the page is drawn and again inside `approve()` under the board's lock, which refuses a located video unless `$locationAccepted` is true. The tick is only a statement; a hand-made post is refused the same way (section A/Q of the b6 test, planted and restored).
- No map link: the existing OutsideServices rules decide a MEMBER's home map and an event place's map, neither of which is "a filming place seen by a manager", so only the numbers are shown. Offering a link would need a new OutsideServices decision (and its host named only there) — raise it if wanted.

## Privacy wording (for the privacy page; I did not touch privacy/policy.php, B3 owns it)
Suggested sentence: "If you send a video with a suggested notice, it is stored exactly as you sent it, so details your phone saved in it, such as where and when it was filmed, stay inside it. Before a manager approves your notice they can see those details. Once approved, the video is public on the board, with whatever it holds."

## Not done / limits
- GdprEraser and the personal-data catalogue: nothing new is stored, so no entry is needed.
- The reader understands only the common MP4/MOV places (`©xyz`, Apple `keys`/`ilst`); a place held in another maker's atom or a separate track is not seen, and the box says so.
- Pre-existing failures I did not cause (files B3 owns / has modified, uncommitted): check_api_spec_matches_code (api/noticeboard/count), check_no_outside_qr_service, check_noticeboard_bundle_hooks, check_settings_defaults_current, check_settings_labelled, and `noticeboard-manage-pages-selftest` D5 ("a removed notice is not listed any more").
