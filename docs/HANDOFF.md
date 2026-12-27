# Handoff — 27 December 2026, 16:50

The one handoff for this project, for every AI tool and every person (D-302). Current state only: overwrite it, never append.
Start with `AGENTS.md`; goals, requirements and plans are in `docs/PROJECT.md`; what is and is not done is in GitHub issues.

## Where the work is
- Release branch: `feat/settings-delegation`, pushed at `1c453c05`. PR #1280 into `alpha` is open as a DRAFT.
- This branch, `wip/after-1.6.0`: that commit plus the handoff move. No PR. It becomes the working branch once #1280 is merged.
- `version.php` says 1.6.0; the next build will be named `v1.6.0-alpha.4` (D-300).
- Both new features are built, checked, fixed and merged. Each was checked by a separate Opus agent; no Codex review, as the owner chose. The later CI and test fixes have not been independently checked.

## Next, in this order
1. #1280: 31 checks passed; "Self-tests on a database (MySQL 8.0.36)" and "Whole self-test suite on PHP 8.6" were still running. Run `gh pr checks 1280`, fix anything red. A push restarts every check (about 3 hours), so do not push to that branch without need.
2. When every check is green: `gh pr ready 1280`, then `gh pr merge 1280 --squash --match-head-commit <sha>` (auto-merge may do it). Confirm the pre-release `v1.6.0-alpha.4` appears (`gh release list`). The owner approved opening and merging.
3. After the merge: close #1269, #1268, #1264, #1275, #1276 with `status: done`; comment on #1227; merge `origin/alpha` into `wip/after-1.6.0` (keep `docs/HANDOFF.md` if `.claude/HANDOFF.md` conflicts).

## Owner's instruction
Proceed autonomously as far as possible before building and releasing 1.6.x. Keep this handoff current.

## Open, not blocking the release
#1277 (install script over an unfinished install from `main`), #1278 (photo follow-ups), #1279 (merge-marker check misses docs), #1241 (needs owner), #1243, #1224, #1194, #1230, #1195 (after pilot). Licence credit wording on #1272 awaits the owner's confirmation.
Unpushed work on this Mac: branch `feat/ux-update` (#1248, two commits plus uncommitted notes; its D-249 number clashes). Junk branches `mine`, `side`, `theirs`, `trunk` and old worktrees: deleting waits for the owner. No `release-candidate` branch exists.
