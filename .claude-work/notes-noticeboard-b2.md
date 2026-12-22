# Noticeboard B2 — notes for the coordinator (board script part 1 + board API)

## RELEASE-NOTES.md lines (under "## Unreleased")
- The noticeboard shows the board's own name as its subtitle when it is not the organisation's name.
- Videos on the noticeboard no longer start by themselves on the wall: a card shows the first picture with a play mark, and the video plays when the notice is opened (not when "reduce motion" is on).
- Noticeboard managers can save a notice as a draft (only managers see it), see a live preview of the card while editing, and add a "Describe the picture" text and longer "Details" to a notice.
- Closing the noticeboard form with unsaved changes now asks "Discard this notice?" in the page; leaving the page also warns.
- The noticeboard form says which pictures and videos it accepts and how big they may be, shows a preview, and takes dropped or pasted pictures.
- The noticeboard's editor lists every notice, including ended ones and drafts, with a mark.
- Links that open another page from the noticeboard open in a new tab with no link back to the portal, and the event page button says it opens in a new tab.
- On phones the noticeboard page scrolls normally and its columns never get wider than the screen.
- The board title colour chosen for a board is used again (a stray comment in the page had made it black).
- Adding, changing, drafting or removing a notice is written to the activity log (number and title only).
- After saving, the noticeboard shows the plain-words notes the portal made (for example "http changed to https").

## DEV_NOTES.md text (one line per hand-edit; also add to the list of hand-edits)
28. window.open: every call has 'noopener,noreferrer'; visit() opens only http(s) addresses; the opened view has a visible "Event page on <site> (opens in a new tab)" anchor with rel="noopener noreferrer". Guard: check_noticeboard_bundle_hooks.py (any window.open without both words fails).
29. Phone layout: @media (max-width:600px) classes nb-root/nb-board/nb-frame/nb-scroller/nb-fade/nb-hint stop the fixed 100vh frame; grid columns use minmax(min(colWidth,100%),1fr).
30. Drawer list: refreshManageList() asks host.loadAll() (the list with ?ended=1, managers only); isPast honours p.ended===true; rows carry data-ended-mark / data-draft-mark.
31. Discard question: blankForm() stores a fingerprint; formDirty() compares it; Escape, backdrop, cross and Add/Edit on another notice ask first (data-discard-dialog); componentDidUpdate calls window.PortalWarnUnsaved.set('noticeboard', dirty). PortalWarnUnsaved (portal-form-keep.js: set(name,on), any()) is the ONE page-wide hook for a scripted screen; there is no second warning script.
32. Uploads: host.uploadLimits {maxBytes, types, label} drive fileProblem()/takeFile(); drop (onDragOver/onDrop) and paste (onPaste) use the same path; data-upload-hint, data-upload-preview.
33. Video: card = <video src="…#t=0.1" preload="metadata" muted> with no autoplay plus data-play-mark; opened view plays (autoplay muted loop controls) unless reduced motion; bobAnim is 'none' under reduced motion.
34. altText: "Describe the picture" input (data-alt-text, 255) saved as altText; img alt = altText or title.
35. details: textarea (#nb-details, 2000) saved as details; shown as TEXT in data-notice-details (white-space:pre-wrap). Never innerHTML.
36. Drafts: saveForm(asDraft) sends draft; "Save as draft" button, draft badge, count excludes drafts, live preview from display() with _decor.
37. members' PDF link (data-pdf-link): drawn only when host.pdfUrl(id) returns an address (page passes pdfAvailable = NoticeFiles::pdfAvailable()); needs a next date.
Also fixed pre-existing hand-edit 27: a `/* … */` comment inside a style attribute is split on its colon by cssToObj and swallows the next property (it made the heading colour drop). LESSON: never put a comment containing ":" inside a template style attribute; put an HTML comment before the element.

## Workflow / runner additions needed (I may not edit these)
- tools/run-all-selftests.sh and a workflow: add `node tools/form-keep-browser-selftest.mjs` if not present (now 37 checks) and keep `node tools/noticeboard-board-browser-selftest.mjs` (109 checks).
- check_noticeboard_bundle_hooks.py has 54 self-test cases (was 38).

## Not run
- tools/noticeboard-ics-pdf-selftest.php refuses here: no dompdf (SELFTEST_DOMPDF_DIR).
- PDF link drawn when pdfAvailable is true was not driven with a real PDF; the browser test checks only that no link shows without a next date.
- Welsh strings for the new words are B5's job.

## api-spec.json
Added request property `draft` (boolean, 422 if not boolean). save.php now rejects a non-boolean draft.
