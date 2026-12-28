# Handoff — 28 December 2026: building the 1.6.1 pilot zip

The one handoff for this project, for every AI tool and every person (D-302). Current state only: overwrite it, never append.
Start with `AGENTS.md`; goals, requirements and plans are in `docs/PROJECT.md`; what is and is not done is in GitHub issues.

## Where the work is
- **1.6.0 is out to testers.** PR #1280 was merged into `alpha` (`7a87eae5`) after all 33 checks passed, and the pre-release `v1.6.0-alpha.4` is published. The downloaded zip matches its checksum and names that commit.
- Working branch: `wip/after-1.6.0` (current `alpha` plus the handoff move, D-302, issue #1281). No PR; `alpha` still has the old `.claude/HANDOFF.md` until the next one.
- No Codex review of 1.6.0, as the owner chose. Each feature was checked by a separate Opus agent; the last CI and test fixes were not.

## Next, in this order
1. **Owner asked (28 December):** finish the UX update work (#1248 one-step upgrade, #1249 fingerprinted assets), then build a new installable and upgradeable zip for their pilot. Both are now ported onto `wip/after-1.6.0` as version 1.6.1 (D-303, migration 519); local commits, not pushed yet.
2. Running: an independent Opus check, the upgrade harness, and related self-tests. Fix what they find, push.
3. Build the zip locally (`bash tools/package/build.sh`, see its header; D-237) and verify it. Do not publish or merge without the owner's word.

## Owner's instruction
Keep this handoff current. Deleting anything needs their approval of an exact list.

## Open, not blocking the release
#1277 (install script over an unfinished install from `main`), #1278 (photo follow-ups), #1279 (merge-marker check misses docs), #1241 (needs owner), #1243, #1224, #1194, #1230, #1195 (after pilot). Licence credit wording on #1272 awaits the owner's confirmation.
The old `feat/ux-update` branch and its worktree are now superseded but not deleted. Junk branches `mine`, `side`, `theirs`, `trunk` and old worktrees: deleting waits for the owner. No `release-candidate` branch exists.
