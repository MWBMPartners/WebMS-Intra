# D-297 · Attendance reports: interactive graphs, PDF reports with graphs, and nested service types

**Date:** 2026-12-22  
**Status:** in force

**Question:** the owner asked that Attendance Reports show the chosen dates as graphs (several types, interactive), offer downloadable PDF reports with graphs and not only CSV or Excel, and list "By Service Type" with the nested types (grand-parent, parent, child).

**Answer:**
- **Graphs:** drawn with a small open-source chart library (Chart.js) **copied into the portal's own files**; nothing is loaded from the internet. Hover for exact figures, switch series on and off, and choose the graph type on the page (bar, line, area, stacked, pie, doughnut).
- **Choices on the page:** any start and end date with year and month shortcuts; group by month, week or service type; break down by class and age group (where classes exist); compare two periods side by side.
- **By Service Type** lists the nested types as a tree with subtotals: a grandparent's row adds its parents' and children's figures, each child is listed under its parent, and the totals never count a session twice.
- **PDF reports with graphs:** the owner chose fixed, standard report formats (a few ready-made designs) **plus the ability for administrators to define new report formats or designs**, and, configurable, an "as it is on screen" PDF for a case where people want it. Charts are drawn by the server as pictures inside the PDF, with the table of numbers beneath. Same access rules as the page; Notes never included.

**Rules out:** loading any chart code or font from an outside host; a PDF that includes free-text Notes; counting a session in two rows of the same total.

**Where:** to be planned in `.claude-work/plan-attendance-reports.md`; part of 1.6.0 (D-287). Builds on D-295 and D-296.
