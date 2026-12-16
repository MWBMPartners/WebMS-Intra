# Handoff — 16 December 2026, overnight run

Branch `claude/alpha-wip`. Owner is asleep; work autonomously to D-236.

## Now
1. Installer and upgrade fixes #1187, #1188, #1189, #1190, #1192: built and tested on the branch, **not yet Opus-checked**.
   Next: Opus check of `17193f89..HEAD`, fix serious findings, PR into alpha, merge when green, confirm the pre-release zip published.
2. Hands-on sweeps of Noticeboard and Calendar/Events running (reports in the session scratchpad, `sweep-noticeboard/`, `sweep-calendar/`).
   Then: Opus High plans, Sonnet Medium builds, Opus checks, PR into alpha per batch (each merge publishes a test zip).
3. Then the same for: people and getting in; running a service; money (strict checking). Large missing features last.

## Notes
- Decisions: D-233, D-234 (installer), D-235 (main left alone, #1191), D-236 (overnight scope).
- Local junk branches `mine`, `side`, `theirs`, `trunk` were made by a leaked GIT_DIR in the pre-push hook (hook fixed). Local only; deleting them waits for the owner.
