# D-302 · One handoff, at docs/HANDOFF.md, for every AI tool

**Date:** 2026-12-27  
**Status:** in force

**Question:** The handoff sat inside one tool's folder. The owner asked: "consolidate the handoff files, we only ever want 1, one that can be accessed by all LLM/AI models/platforms".

**Answer:** The one handoff is `docs/HANDOFF.md`. `.claude/HANDOFF.md` keeps only a one-line pointer. `AGENTS.md`, `GEMINI.md` and the tool folders point at it and never hold a copy.

**Rules out:** a second handoff, one per tool or per branch of work; keeping the handoff inside any tool's folder. Changes only where D-214 put it for this repository.

**Where:** `docs/HANDOFF.md`, `AGENTS.md`, `GEMINI.md`, `.claude/CLAUDE.md`, `.OpenAI/`.
