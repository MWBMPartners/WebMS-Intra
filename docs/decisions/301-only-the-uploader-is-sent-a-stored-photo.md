# D-301 · Photos: only the person who uploaded one is sent the stored file

**Date:** 2026-12-26  
**Status:** in force

**Question:** who may be sent a photo exactly as it is stored, with whatever hidden details it carries (such as where it was taken)? Photos uploaded before 26 December 2026 still carry them.

**Answer:** only the person who uploaded it. Everyone else, administrators included, is sent a cleaned copy, or nothing where no clean copy can be made. A photo whose uploader has been erased has no uploader, so nobody is sent its stored file. New uploads are stored already cleaned.

**How this was decided:** applied from the owner's standing principle (when unsure, share less), while building #1264. It is not the owner's own answer; they may change it.

**Rules out:** an administrator viewing or downloading a member's photo with its location; a "download the original" button for anybody but the uploader.

**Where:** `Photos::viewerMayKeepExif()`, `photos/serve`, `photos/serve-raw`, `photos/view`; checks C18-C23 and D04-D07 in `tools/find-things-selftest.php`.
