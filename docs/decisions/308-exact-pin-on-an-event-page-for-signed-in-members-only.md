# D-308 · An event page shows the exact pin of a possible home to signed-in members only

**Date:** 2026-12-30  
**Status:** in force

**Question:** the owner was asked, on 30 December 2026: an event's own page showed the exact map pin (map links and the what3words location) even for somebody's home, to anybody including search engines. For a place not marked 'a public place', who should see it?

**Answer:** signed-in members only. Visitors and search engines see the written address and nothing exact.

**Rules out:** putting the position or what3words of an unmarked place into a page a signed-out visitor can receive; taking the pin away from signed-in members.

**Where:** `web/_apps/calendar/event.php`. Extends D-306.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
