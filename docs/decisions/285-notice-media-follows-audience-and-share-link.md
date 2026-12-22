# D-285 · A notice's picture or video follows who the board is shown to, plus an optional share link

**Date:** 2026-12-22  
**Status:** in force

**Question:** a notice's picture or video is served to anyone who has its long random web address, whatever the board's audience. Is that right?

**Answer:** no, make it a combination. A picture or video is served only to people the notice's board is shown to, judged each time it is fetched. In addition a manager may switch on a share link for one notice: anyone holding that link can see that notice's picture or video, and the manager can switch the link off again. Pictures and videos on boards that are already public, and on the foyer screen and public website, keep working through the board's own public or share setting.

**Rules out:** serving a private board's picture to anybody holding only the file name; a share link that cannot be switched off; naming individual people for one picture (the owner chose the link, not named people).

**Where:** `web/_apps/noticeboard/media.php` and the board and notice save code; issue #1257. Builds on D-283 (video files allowed) and D-281 (suggested pictures private until approved).
