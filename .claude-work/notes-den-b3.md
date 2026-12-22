# Packages B-3 (recording) and B-5 (API) notes, 22 December 2026

Built: record form (class boxes, who boxes, own-class split boxes, per-type panels switched by a nonce'd script),
`record/save.php`, `api/create.php`, `api/update.php`, `api/list.php`, `api-spec.json`, and in `AttendanceClasses`:
`existingLines()`, `whyTypeChangeRefused()`, `resolveLines()` (the ONE place page and API turn posted lines into rows),
`formFacts()`; `judgeLines()` now also accepts a who with no class when the session is a split class's OWN session.
Test: `tools/attendance-classes-recording-selftest.php` (102 checks, 6 plants, port 9197, wired in run-all + portal-selftests.yml).

Decisions within the brief:
- Form fields: `classCount[id]`, `classWho[id][who]`, `ownWho[who]`; empty box = no line, typed 0 = stored.
- Boxes are offered for LEAF classes (no active child class) plus any class already on the record; a group such as "Children" has no box.
- A class of a one-session service is not offered as a service for a NEW record; old records of it still open and edit.
- A line already on a record keeps the words it was saved with on every edit (rename later does not rewrite history).
- "Counted twice" warning: a session for a class (or its ancestor) on a date where a related session exists asks first
  (`duplicateOf = both|type|date`), never deducts.
- Changing the type of a record holding class lines is refused (page; API 409) unless the classes belong to the new type.
- API: 422 for a refused class/who (same sentences as the page); 409 if counts name no class while the record holds class lines
  unless `replaceClassLines: true`; list adds `parentTypeID`/`parentTypeName`.
Not done / limits: the page script's panel switching is not driven in a real browser (only the Total-label test was re-run);
`attendance-record-selftest` etc. still green. Migration harness not run (no schema change here).
