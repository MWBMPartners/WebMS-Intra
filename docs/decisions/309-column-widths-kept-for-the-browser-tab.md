# D-309 · Column widths can be changed, and are kept for the browser tab

**Date:** 2026-12-31  
**Status:** in force

**Question:** the owner asked, on 31 December 2026, in these words: "Tables, especially those that present data (such as Attendance) should have columns with adjustable widths, so a user can adjust them. Any adjustments are only saved for that browser session".

**Answer:** built as asked. Two points were applied by the assistant from the wording, not decided by the owner: "that browser session" is taken to mean the current browser tab (`sessionStorage`); and lists with no column headings are left as they are, because they have no named columns.

**Rules out:** storing widths on the server or in the member's account; keeping them after the tab is closed.

**Where:** `web/public_html/assets/js/portal-columns.js`, section 7a of `web/public_html/assets/css/portal.css` (#1300).

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
