# Package B-6 (tests and words) notes, 22 December 2026

Built: `tools/attendance-record-browser-selftest.php` (builds a made-up organisation, signs an administrator in, saves the REAL
record page's HTML) + `tools/attendance-record-browser-selftest.mjs` (drives it in Chrome: 20 checks; 4 planted faults red then
restored byte for byte). Wired: run-all-selftests.sh (port 9198) and portal-selftests.yml. Help `attendance.php` extended (setup,
recording, finding, API). FEATURES, CHANGELOG, DEV_NOTES, CLAUDE.md and .OpenAI/CONTEXT.md bullet.
Checked: every attendance test is in run-all and a workflow; no audit script is missing from the workflows; help-pages selftest 100/0.
Not done: RELEASE-NOTES.md left alone (every sentence already there; the file also holds another agent's uncommitted denomination line).
Limits: browser half serves saved HTML without the portal's menu scripts. No attendance code changed; the browser test found no fault.
