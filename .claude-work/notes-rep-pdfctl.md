# Attendance report PDF control (22 December 2026)
Built: report page has a GET form (format select, hidden dates/grouping/split/who/compare, "Use the dates chosen above" tick = useDates=1, Download PDF), works without JS.
pdf.php: useDates=1 makes any format use the chosen dates (sets its dates rule to as-asked); same 400 rules. Without it formats keep their usual dates (Monthly summary = last month, Year at a glance = this year).
JS keeps chart + hide[] fields (and old links) in step; it used to write hide=a,b which pdf.php never read (fixed to hide[]).
Formats page: Try it per switched-on format (format's own dates). Help, RELEASE-NOTES, HANDOFF updated.
Tests: report 132/0, pdf 146 (6 new), formats (2 new), browser 44/44. Plant: dates dropped from form -> A2b red, restored byte-identical.
