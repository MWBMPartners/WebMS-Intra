# D-253 · Directory sync runs once a day and is reported as stopped after 36 hours

**Date:** 2026-12-17  
**Status:** in force

**Note on who decided:** made by Claude on the owner's brief of 17 December 2026 (directory user sync), for the owner to review. These are not the owner's words and the owner has not yet confirmed them.

**Question:** how often the directory sync job is called, and how late it may be before Check this portal says it has stopped.

**Answer:** once a day (suggested 03:45), and 36 hours. This follows D-070 and D-076: a job called once a day gets the nightly figure, a night plus a day's grace, so one missed night is not reported as a fault and two are. The job is needed only while directory sync is switched on, so Check this portal neither reports nor counts it while the sync is off for every active organisation, as for Discipleship and Giving.

**Rules out:** a figure of a few hours (it would warn every day for a job meant to run once); counting the job while nobody uses directory sync.

**Where:** `ScheduledJobs::JOBS['cron/directory-sync']`, `PortalCheck::JOB_NEEDS_FEATURE`, `docs/INSTALL.md` step 6, `tools/scheduled-jobs-selftest.php`.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
