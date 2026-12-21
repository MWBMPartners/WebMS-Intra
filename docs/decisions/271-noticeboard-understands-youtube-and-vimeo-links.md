# D-271 · The noticeboard understands YouTube and Vimeo links

**Date:** 2026-12-21  
**Status:** in force

**Question:** a YouTube link used as a notice's video shows no picture and does not play (#1257). What should it do?

**Answer:** the owner chose, in answer to questions put to them:
- Understand YouTube and Vimeo links as well as direct video files.
- Show the video's picture on the card and play the video when the notice is opened, using YouTube's privacy-enhanced player and Vimeo's player.
- Load the picture directly from the video company. The owner declined the choice of copying the picture once to the portal. Everyone who sees the board therefore contacts that company, whether or not they play the video, and both companies are named on the privacy pages.

**Rules out:** treating a watch page as a video file; accepting a look-alike address; contacting a video company from the server on every page view (a Vimeo picture address is looked up once, when the notice is saved).

**Where:** `.claude-work/design-noticeboards.md` section PV; issue #1257.
