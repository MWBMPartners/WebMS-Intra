# D-283 · Members may send a video file with a suggested notice

**Date:** 2026-12-21  
**Status:** in force

**Question:** a video filmed on a phone can carry where it was filmed, and the portal cannot remove that from a video the way it does from a picture. Should a member's suggested notice refuse video files (links to YouTube or Vimeo would still work)?

**Answer:** no. A member may send a picture or a video file, as D-281 said. A video file is stored as sent, so the place it was filmed stays inside it and becomes public if a manager approves the notice.

**Rules out:** refusing video files on suggestions. A fix that strips a video's location data would be a new decision.

**Where:** `web/_core/NoticeboardSuggestions.php` (`acceptFile`), `web/_apps/noticeboard/suggest.php`; issue #1257. Supersedes the narrowing made in commit `edfbfbe`; amends nothing in D-281.
