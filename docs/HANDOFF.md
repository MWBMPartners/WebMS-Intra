# Handoff — 30 December 2026: building version 1.7.0, last batch in progress

The one handoff for this project, for every AI tool and every person (D-302). Current state only: overwrite it, never append.
Start with `AGENTS.md`; goals, requirements and plans are in `docs/PROJECT.md`; what is and is not done is in GitHub issues.

## Where the work is
- Branch `wip/after-1.6.0`. Version 1.7.0 = twelve bundles (D-304 to D-308), plan `.claude/plans/1.7.0-build-plan.md`.
- Batches 1 to 4 are built, checked by separate Claude (Opus) agents, committed and pushed: `a734bcfa`, `cf60033e`,
  `5f9ebd22`, `ab3e67f7` (plus `41501d9c`, a test fix).
- Batch 5 is being built, **uncommitted on disk**: G1 settings history (#484), B2 (#1119, #1114), F3 (#928), and
  migration `525_settings_history_index.sql` with its `full_schema.sql` rows (checked against a fresh install).
  Builders' notes: `.claude-work/1.7.0/G1.md`, `B2.md`, `F3.md` (that folder is local, not in git).
- `web/_core/version.php` still says 1.6.3. Last published zip for the pilot: 1.6.3 from `4c1bc276`, in
  `Build Infrastructure/Releases/LocalReview/WebMS-Intra-pilot/1.6.3-4c1bc276/`.

## Next, in this order
1. Check batch 5 (G1 its own checker; up to three rounds, D-204), wire new tests into `tools/run-all-selftests.sh`
   and `.github/workflows/portal-selftests.yml`, add changelog, release note, developer note and feature lines.
2. One pass over the seams: `api-spec.json`, `NotifyPrefs`, the personal-data catalogue, the retention sweep.
3. Full migration harness, whole self-test suite in batches, `version.php` to 1.7.0, release-notes heading,
   upgrade rehearsal 1.6.3 to 1.7.0, package self-test, build the pilot zip.
4. Issues fixed here stay open until the work reaches `alpha`.

## Running the tests on this Mac
- The whole suite at once fills the in-memory database: run it in batches of about 40.
- No `mysql` client installed: a stand-in that runs the client inside the test's container
  (`--default-character-set=utf8mb4`) makes those tests pass. `mail-queue-selftest.php` needs
  `-d memory_limit=2G`.
- Tested so far for 1.7.0: PHP 8.6.1, MySQL 8.0.36 (some probes on others). NOT run: GitHub checks (no PR), Codex,
  PHP 8.4/8.5, the whole suite, the upgrade rehearsal, a real host.

## Waiting on the owner
- A pull request into `alpha` (only when the owner asks).
- Whether to install poppler, mysql-client, qrencode, PHP 8.4 and PHP 8.5 so three skipped tests can run.
- What to delete to free disk space (34 GB free). Docker has 94 unnamed leftover volumes, not shown to be ours.
