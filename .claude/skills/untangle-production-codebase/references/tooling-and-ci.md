# Tooling and CI

## How a new check is adopted

| Stage | Meaning | Moves on when |
|---|---|---|
| Observe | Run locally or as a report; record the count of violations | The count is stable and each kind of violation is understood |
| Advisory | CI runs it and reports, but the job exits 0 | Maintainers agree the signal is worth acting on |
| Ratchet | Existing violations are frozen in a baseline that may only shrink; new ones fail | The baseline is small enough to clear, or the user decides to block |
| Blocking | Any violation fails CI | |

Advisory means a job that reports and exits 0 (like `tools/qa/new-tests-on-base.sh`), not
`continue-on-error: true`: the quality ratchet counts `continue-on-error` and fails a PR that adds
one.

Every new check is a quality-gate change: it needs an ADR under `docs/adr/` and an update to the
Quality Gates section of `AGENTS.md`.

## What this repository enforces today

The source of truth is `docs/adr/0001-enforceable-quality-gates.md` and the Quality Gates section of
`AGENTS.md`; this list only orients.

- PHPStan at a fixed level with a shrink-only baseline (`phpstan.neon.dist`, `phpstan-baseline.neon`).
- The quality ratchet (`tools/qa/quality-ratchet.js`): suppression counts, baseline size, ignore
  rules, test skips, work markers and `continue-on-error` may not grow; the PHPStan level, phpcs
  rulesets, PHPUnit strict flags, test method count and required CI commands may not shrink. It
  compares each PR with its base commit.
- phpcs with the WordPress standard, PHP compatibility, PHPUnit and the Node suites in CI.
- A maintainer can approve an exception with the `quality-exception` label and the PR template's
  Quality Exception section; the ratchet then reports without failing.

A refactor slice never loosens any of these. When a slice clears baseline entries or suppressions,
the lower number becomes the new floor automatically, because the ratchet compares with the base.

## Candidates for later stages

None of these is installed here. Read each tool's current documentation before adopting it, and
adopt it through the stages above.

- Layer rules for PHP (for example deptrac): fail when a namespace depends on one it should not.
  Useful once the intended layers are written down.
- Mutation testing (Infection for PHP, StrykerJS for JS): measures whether tests fail when code
  changes, which is what a behaviour oracle needs. Expensive; start on one directory.
- Unused-code finders for JS assume module graphs. The browser files in `assets/js/` are standalone
  scripts, so such tools would likely find little here; this is a judgement, not a measured result.
