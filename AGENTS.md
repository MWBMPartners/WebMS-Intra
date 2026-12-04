# AGENTS.md — read this before working on WebMS-Intra

Before doing anything else, read:

1. `.OpenAI/CONTEXT.md` — what this product is and every standing rule it
   runs under, in plain English.
2. `.OpenAI/MEMORY.md` — real bugs and traps already found in this
   codebase, so they are not found a second time.
3. `.claude/CLAUDE.md`, with the three folder-specific rules in
   `.claude/rules/` — the source of truth for the rules above; if
   `.OpenAI/CONTEXT.md` ever disagrees with them, they are right, not this
   file (`AGENTS.md`) and not `CONTEXT.md`.
4. The top of `.claude/HANDOFF.md` — the current state of the work and what
   to do next.

The most important rules, briefly:

- **Write everything in plain, ordinary English** — chat replies, code
  comments, commit messages, issues, pull requests — for a capable reader
  who does not work on this system.
- **Every change that could do real harm (code, data, money, credentials,
  personal details, safety gates) is reviewed by a different AI system from
  the one that built it** — documentation, notes and renames are not (owner,
  5 October 2026) — and reviewed again after each fix, until a round finds no
  real problem (what counts as one is defined in `.OpenAI/CONTEXT.md`,
  rule 2).
- **One source of truth per job (D-214):** `.claude/HANDOFF.md` (the one handoff) and `docs/PROJECT.md` (goals, requirements and prerequisites, plans) are kept current as the work happens and are written for any LLM platform to resume from; GitHub issues and milestones are the source of truth for what is done; documentation and the API description are corrected with every change.
- **Merging into `alpha` (D-226):** allowed ahead of the Codex review once the deploy secrets are in place (the first one went ahead without them, with deploying off, D-230); no other branch.
- **Releases are made by the release branches (D-225):** add a plain-English line to `RELEASE-NOTES.md` with every
  change under `web/`, and never push a `v*` tag by hand.
- **Keep `.claude/HANDOFF.md` current as the work happens**, so any AI
  coding tool can resume the work cold at any point.
