# D-257 · Anonymous prayer requests have their own chat notice

**Date:** 2026-12-18  
**Status:** in force

**Question:** should a chat alert (Teams, Slack and so on) ever say that an anonymous prayer request was shared? Until now it never did.

**Answer:** the owner chose a setting, not a fixed rule. There is a separate notice, "An ANONYMOUS prayer request is shared with everyone", which is off for every channel until an administrator ticks it. It uses the same words as the ordinary notice ("A new prayer request was shared.") and never says it was anonymous, never carries any of the request's words and never names anybody. Private requests are still never announced.

**Rules out:** announcing anonymous requests without a switch; putting any words or name of a request in a notice.

**Where:** `ChatAlerts::EVENTS['prayer.anonymous']`, `prayer-requests/save.php`, `prayer-requests/moderate.php`; test `tools/chat-alerts-selftest.php`.
