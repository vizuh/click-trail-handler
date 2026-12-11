# Notice

This skill was written for this repository from a report the maintainer supplied, titled
"Production-Grade Untangle Codebase Skill for AI Coding Agents". The report describes a skill
package of its own; that package was not available here, so none of its files were copied. The
workflow, rules and templates here were re-created from the report's description and adapted to
this repository (WordPress runtime, existing quality gates, existing tests).

The report says it builds on:

- CaldoAI's `untangle-codebase` skill, for the core question (should these pieces change
  together?), the four kinds of finding, and the use of git history as evidence. The report
  describes that repository as MIT licensed, copyright 2026 Maze.
- Skills in `mattpocock/skills` (`improve-codebase-architecture`, `codebase-design`, `tdd`,
  `retro`), described in the report as MIT licensed, copyright 2026 Matt Pocock.
- D. L. Parnas's information-hiding argument: modules should be drawn around the design decisions
  likely to change.

None of those projects or their licenses were checked for this adaptation, and no text or code
from them is included here. The ideas are credited because the report credits them.

The scripts in `scripts/` and every example in this skill were written and run against this
repository.
