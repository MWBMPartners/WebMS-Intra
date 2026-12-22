# D-268 · Noticeboards: several boards, a manage section, a combined board, colours, and the share-link fix

**Date:** 2026-12-21  
**Status:** in force

**Question:** how should the noticeboard grow so it can be embedded, managed apart from the board itself, split into several boards, combined, coloured, and shared correctly (#1257)?

**Answer:** the owner chose, in answer to questions put to them:
- Several boards per organisation, a separate manage section, separate managers per board, a combined board and per-board colours.
- A board with no colours chosen keeps today's look; it does not take the organisation's Dashboard colour.
- The combined board shows every notice that is live on its own board and that its board's managers have allowed to be shared, from boards open to every member of the same organisation.
- Only administrators and holders of the new "Manage every noticeboard" permission choose a board's managers.
- Colours that are very hard to read are refused (below 3:1); weak ones (below 4.5:1) need a tick box.
- The share link and QR of a public notice point at a public address for that notice, never at the signed-in noticeboard page; this bug fix is built first.

**Rules out:** falling back to the organisation's Dashboard colour; a board's own managers adding managers; the combined board drawing from another organisation or from a board that is not open to every member; a share link for a public notice that needs a sign-in.

**Where:** the plan and build order are in `.claude-work/design-noticeboards.md`; issue #1257.
