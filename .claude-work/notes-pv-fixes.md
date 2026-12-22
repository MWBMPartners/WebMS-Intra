# Noticeboard PV fixes (#1257) — notes for DEV_NOTES.md

Bundle `noticeboard.noeval.js` hand-edits, next numbers after 19 (line 1 of the file lists them):
- 20 — both upload branches (host.upload and the data-URL fallback) now clear canva, canvaCode, videoSite and videoUrl. Before, uploading a picture over a Canva or video notice left `canva` set, and the portal's judge() kept the Canva/video and silently dropped the picture. Also cleared when a new address is pasted, Canva code is pasted, or Remove is pressed.
- 21 — (template + form) the form of a YouTube/Vimeo notice says "Video link (YouTube or Vimeo)" and shows the original watch address (videoUrl) in the address box; the green banner says "Video link (YouTube) attached" instead of "Canva design embedded". openEdit copies videoSite/videoUrl into the form and leaves the Canva code box empty for a video notice.
Browser test: section Q of tools/noticeboard-board-browser-selftest.mjs (Q1-Q3, all three red on the previous bundle, measured).
Also: PER_FILE counts in check_outside_hosts_named.py (api-spec.json, help/noticeboard.php); poster-feed fixtures carry videoUrl/embedUrl (check_public_door_schema.py, public-door-selftest.php, public-door-script-selftest.mjs); privacy wording (OutsideServices::NAMED['embeddedContent'] 'when') and the noticeboard help now say the video picture also loads on the public website's poster list.
Not run here (no database on this machine): tools/outside-services-selftest.php, tools/public-door-selftest.php, tools/public-door-script-selftest.mjs (not run; only the fixture shape changed).
