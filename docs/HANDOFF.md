# Handoff — 29 December 2026: 1.6.2 pilot zip built, waiting on the owner's install

The one handoff for this project, for every AI tool and every person (D-302). Current state only: overwrite it, never append.
Start with `AGENTS.md`; goals, requirements and plans are in `docs/PROJECT.md`; what is and is not done is in GitHub issues.

## Where the work is
- **1.6.2 pilot zip is built** from `de9715b6` (branch `wip/after-1.6.0`, pushed, no PR): `Build Infrastructure/Releases/LocalReview/WebMS-Intra-pilot/1.6.2-de9715b6/webms-intra-1.6.2-live-de9715b6.zip` (with `.sha256`). Not published on GitHub. It replaces the 1.6.1 zip.
- It is 1.6.1 (one-step upgrading #1248, fingerprinted assets #1249) plus: error reports drop typed search words (#1094) and the upgrade findings (#1282).
- Tested: every audit check; upgrade pages, error words, settings secrets, outside services, backup and restore, erasure pages; the 1.6.1 zip with its database upgraded to this zip on MySQL 8.0.36. Opus check of the fixes and re-check: clean.
- NOT run: GitHub checks (no PR), the whole self-test suite, MariaDB or MySQL 8.4, the real host, Codex.
- `alpha` has 1.6.0 (`7a87eae5`, pre-release `v1.6.0-alpha.4`).

## Next, in this order
1. The owner installs the zip on the pilot and reports.
2. A pull request from `wip/after-1.6.0` into `alpha` when the owner asks for it.
3. #1248, #1249, #1094, #1282 and #1281 stay open until the work reaches `alpha`.
4. The owner to say what to delete to free disk space (12-18 GB free of 1.8 TB on 29 December).

## Owner's instruction
Keep this handoff current. Deleting anything needs their approval of an exact list.

## Open, not blocking the release
#1277 (install script over an unfinished install from `main`; about 45 tables, left open), #1278 (photo follow-ups), #1279 (merge-marker check misses docs), #1241 (needs owner), #1243, #1224, #1194, #1230, #1195 (after pilot). Licence credit wording on #1272 awaits the owner's confirmation.
The old `feat/ux-update` branch and its worktree are now superseded but not deleted. Junk branches `mine`, `side`, `theirs`, `trunk` and old worktrees: deleting waits for the owner. No `release-candidate` branch exists.
