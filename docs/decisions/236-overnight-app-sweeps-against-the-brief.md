# D-236 · Overnight app sweeps against the brief: what, in what order, and how far

**Date:** 2026-12-16  
**Status:** in force

**Question:** which apps get tested against the original brief and improved overnight, what happens to parts of the brief that were never built, what gets most attention, and how far may finished work go without asking?

**Answer:** the owner chose: Noticeboard and Calendar/Events/Year planner first, then people and getting in (sign-in, dashboard, users, invites, directory, announcements), then running a service (rotas, service plans, worship, attendance, visitors), then money (expenses, giving, payments). Bugs, polish and small or medium gaps first; larger missing features after those. Most attention to: a PDF-exported year planner, a printed year planner which may be split over two or more A4 sheets, members on their phones, and the public church website. Each finished, tested and Opus-checked batch is merged into `alpha`, which publishes an updated test zip; the installer fixes go first.

**Rules out:** taking any of it to `beta` or `main`; building large features before the bugs and smaller gaps.

**Where:** issues raised from each sweep.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
