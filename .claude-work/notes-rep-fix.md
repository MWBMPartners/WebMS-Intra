# For the B-3 package: count lines lose `classTypeID` and `who` when a record is edited

Found by the independent check of 22 December 2026 (finding 13), not fixed here on purpose.

- `web/_apps/attendance/record/save.php` (about line 363) and `web/_apps/attendance/api/update.php` (about line 230)
  delete a record's count lines and write them again with only the label, the number and the order.
- The columns `classTypeID` (which class a line is for) and `who` (leaders, helpers or everybody) are NOT written back.
- Nothing writes those two columns yet, so no data is lost today. The first time anything does (the class-by-class
  entry screen), editing and saving any such record would silently turn its lines into "no class, everybody".
- Fix when that screen is built: read the two columns with the existing lines, carry them through the rewrite, and add
  a test that edits a record whose lines carry both and reads them back unchanged.
- Related: `AttendanceClasses::judgeLines()` and `judgeType()` are not called by any page yet.

# Left alone in the same package

- "Adults" and "adults" show as two rows in "Headcount by group" (the page now joins labels exactly as typed). Totals are
  unchanged. Folding case needs the grouping done in the database's own comparison, as `AttendanceWalkins` does; it was
  not trivial to do safely for the chart too, so it is left for a small follow-up.
- A chart with exactly eight parts is drawn whole on the page but folded into "Other" in the PDF (the page folds past
  eight, the PDF past seven). A part switched off by its own key is then not found in the PDF's "Other".
