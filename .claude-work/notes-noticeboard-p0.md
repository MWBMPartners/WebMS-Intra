# Noticeboard P0 (#1257): share link and QR

Built: bundle hand-edits 16 (shareUrl asks host.shareUrl first) and 17 (QR line from host.shareNote, template `{{ shareNote }}`);
api/noticeboard/list adds `share:{url,isPublic}`; index.php host gets `shares`, `shareUrl`, `shareNote`;
PublicDoor `notice/{n}` page (NOTICE_PREFIX, NOTICE_CSS, noticeNumberFrom, renderNotice/noticeMeta/noticeAddresses; posters() got `$onlyId`; pageCsp/pageHeaderLines/sendPageHeaders take the CSS);
new hard gate tools/audit-checks/check_noticeboard_bundle_hooks.py (+ --self-test, 11 cases) wired in pr-security.yml;
tests: public-door-selftest NT01-NT12 (expected count 387 -> 399), two-step-selftest Z4a/Z4b (207 -> 209), browser selftest M1-M7;
api-spec.json (`share`), DEV_NOTES.md, RELEASE-NOTES.md.

Passed here (MariaDB 10.11, PHP 8.3, Chrome): php -l on all changed PHP; all 106 audit scripts (one failure found and fixed: check_public_door_reads wants renderers given arrays only -> noticeAddresses()); bundle-hooks gate + self-test; check_no_outside_qr_service, api-spec checks; browser selftest 74/74; public-door-selftest 138 checks green up to section V; two-step-selftest 205/209.
Plants shown red: bundle call removed (M1,M3,M5), page shareUrl renamed (M1,M3,M5); door: leading zero allowed (NT08), og:url from request host (NT05), CSP hash of wrong CSS (NT06), onlyId clause dropped (NT04, NT08-NT11).
Could not run: public-door-selftest from section V on (needs Dom\HTMLDocument, PHP 8.4+), so its final count check (399) is unproven here and its own plants (section P) did not run; two-step-selftest K56-K59 fail here (passkey setting-read stand-in; unrelated files, NOT verified against HEAD); sign-in in the organisation-name-first address mode is not tested (no harness); the migration harness not relevant (no migration).
Decisions: the page title uses " - "; when-words come from posterWhenWords() (the door's own reading) not NoticeboardPosters::whenWords(); the notice page is sent noindex like the other door pages; a just-saved notice has no `share` until the list reloads (falls back to today's behaviour); a video-only notice shows no picture (the page's CSP allows no media).
