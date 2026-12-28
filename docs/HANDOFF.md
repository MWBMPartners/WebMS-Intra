# Handoff — 28 December 2026: 1.6.1 pilot zip built, waiting on the owner's install

The one handoff for this project, for every AI tool and every person (D-302). Current state only: overwrite it, never append.
Start with `AGENTS.md`; goals, requirements and plans are in `docs/PROJECT.md`; what is and is not done is in GitHub issues.

## Where the work is
- **1.6.1 pilot zip is built** from `686059b9` (branch `wip/after-1.6.0`, pushed, no PR): `Build Infrastructure/Releases/LocalReview/WebMS-Intra-pilot/1.6.1-686059b9/webms-intra-1.6.1-live-686059b9.zip` (with `.sha256`). Not published on GitHub.
- It adds one-step upgrading (#1248, D-303, migration 519) and fingerprinted assets (#1249) to 1.6.0.
- Tested: every audit check; upgrade pages (180), backup and restore (604), installer (198), package (379), sign-in and service worker tests; upgrade harness on MySQL 8.0.36; this zip unpacked over the 1.4.1 and 1.6.0 packages upgraded itself. Three Opus checks, the last clean.
- NOT run: GitHub checks (no PR), the whole self-test suite, MariaDB or MySQL 8.4, the real host, Codex.
- `alpha` has 1.6.0 (`7a87eae5`, pre-release `v1.6.0-alpha.4`).

## Next, in this order
1. The owner installs the zip on the pilot and reports.
2. A pull request from `wip/after-1.6.0` into `alpha` when the owner asks for it.
3. Follow-ups: #1282 (minor upgrade findings). #1248 and #1249 stay open until the work reaches `alpha`.
4. The owner to say whether to list old worktrees and archived handoffs for deletion.

## Owner's instruction
Keep this handoff current. Deleting anything needs their approval of an exact list.

## Open, not blocking the release
#1277 (install script over an unfinished install from `main`), #1278 (photo follow-ups), #1279 (merge-marker check misses docs), #1241 (needs owner), #1243, #1224, #1194, #1230, #1195 (after pilot). Licence credit wording on #1272 awaits the owner's confirmation.
The old `feat/ux-update` branch and its worktree are now superseded but not deleted. Junk branches `mine`, `side`, `theirs`, `trunk` and old worktrees: deleting waits for the owner. No `release-candidate` branch exists.
