# D-284 · A manager may open a video's filming place on a map

**Date:** 2026-12-22  
**Status:** in force

**Question:** when a manager sees where a member's suggested video was filmed (D-283), should there be a link to view that spot on a map?

**Answer:** yes. The page shows the figures and a plain link, which opens the place on a map only when the manager chooses to click it. Nothing is loaded from the map company when the page is drawn. The map company is named in the one place the portal names outside companies (`OutsideServices`), and the link follows that place's rules: it is shown only where those rules allow a map for managers, and is otherwise left out.

**Rules out:** a map drawn inside the page (that would send the location to the map company on every view); naming the map host anywhere else in the code.

**Where:** `web/_core/OutsideServices.php`, `web/_apps/noticeboard/manage/suggestions.php`; issue #1257. Builds on D-283.
