# ADR 0001: Enforceable quality gates instead of accumulated agent instructions

- **Status**: accepted (2026-12-10)
- **Scope**: this repository. The scripts are written to be portable to a shared standards package later.

## Context

Most changes here are written by coding agents. Instructions in Markdown are followed probabilistically,
and when a check fails the cheapest path for an agent is often to loosen the check (a `phpcs:ignore`, a
skipped test, a baseline entry) rather than fix the code. Recent failures that a check would have caught:

- #272: unqualified `GFAPI::get_forms()` inside `namespace CLICUTCL\Admin` resolved to
  `CLICUTCL\Admin\GFAPI` and stopped the whole Conflict Scan with a fatal error on Gravity Forms,
  Formidable and Forminator sites. PHPCS does not resolve class names; static analysis does.
- Three adapter PRs (#277, #279, #282) each needed hand repair of the doc lists that enumerate form
  platform slugs, because each was written before the previous one merged.

## Decision

1. **PHPStan, level 5**, with `szepeviktor/phpstan-wordpress` and the WordPress stubs
   (`phpstan.neon.dist`). `treatPhpDocTypesAsCertain: false`, because WordPress data rarely matches its
   docblocks and the defensive checks around it are intended. Missing classes and functions of the
   optional third-party plugins are ignored by a rule that only matches names outside `CLICUTCL\`, so an
   unqualified global class inside our namespace (the #272 bug) is always reported. The 59 findings on
   main when this landed are in `phpstan-baseline.neon`; PHPStan fails on unmatched baseline entries, so
   fixing one forces its removal.
2. **Quality ratchet** (`tools/qa/quality-ratchet.js`, tested by `tools/qa/quality-ratchet.test.js`).
   Each metric is computed on the base commit and on the change; there is no baseline file to edit.
   May not grow: phpcs suppressions in plugin PHP, `@phpstan-ignore`, PHPStan baseline errors,
   `ignoreErrors` rules, phpcs exclusions, test skips, JS lint suppressions, TODO/FIXME/HACK in shipped
   code, `continue-on-error`. May not shrink: PHPStan level, phpcs rule sets, PHPUnit strict flags,
   PHPUnit test methods, required gate commands in the workflows. The ratchet script itself may not
   change without the exception label.
3. **Exceptions** need the `quality-exception` label, applied by a maintainer after reading the reason
   in the PR. The ratchet then reports instead of failing. The label is visible in the PR timeline.
4. **New tests on base** (`tools/qa/new-tests-on-base.sh`), advisory: added PHPUnit test files run
   against the base commit's code. A new test that already passes there did not show that the change
   did anything. Advisory because refactors and regression tests for existing behaviour pass on base
   legitimately.
5. **Contract test for the form-platform registry** (`tests/unit/FormPlatformRegistryContractTest.php`):
   adapter files, the register map, `PLATFORM_KEYS`, the `form_capture` defaults and the three doc
   lists of slugs must agree.
6. **AGENTS.md** gains short sections on the gates, comment policy, classifying corrections, and
   refactoring slices. It points at the checks instead of restating them.

## Baseline when introduced (main at 30f7ddd)

| Metric | Value |
|---|---:|
| phpcs:ignore / phpcs:disable in plugin PHP | 250 |
| PHPStan level 5 findings (baselined) | 59 |
| PHPUnit test methods | 959 |
| Test skips, `@phpstan-ignore`, JS lint suppressions, TODO/FIXME/HACK in shipped code | 0 |

The ratchet prints the full table into each CI run's summary, which is the trend record.

## Considered and not adopted now

- **ESLint** for `assets/js`: there is no JS lint setup yet and the code is plain browser JS. Worth a
  separate change with its own baseline.
- **Semgrep / ast-grep custom rules**: no recurring failure today that PHPStan, PHPCS or a test does not
  already catch. Add one when a pattern recurs.
- **jscpd, Knip, dependency-cruiser**: aimed at TypeScript/JS module graphs; low signal for a WordPress
  plugin whose entry points are hook names.
- **Stryker / Infection mutation testing**: useful on targeted modules (consent, dedupe, claim lock);
  not as a global gate.
- **Gitleaks**: the official GitHub Action needs a licence for organisation accounts; GitHub secret
  scanning settings could not be read from the session that wrote this ADR. To verify in repository
  settings.
- **PHPStan level 6+**: 485 findings on main, almost all missing array shapes. Raise the level once
  the level 5 baseline is small.
- **A shared `vizuh-engineering-standards` package**: the scripts here have no ClickTrail-specific
  dependencies except the file globs and the required-command list, so they can move once a second
  repository adopts them.

## Consequences

- An agent that loosens a gate gets a red check naming the metric, instead of a green build.
- Removing a test or a CI step now needs the exception label, including legitimate removals.
- Renaming a gate command in the workflows means updating `REQUIRED_CI_COMMANDS` in the ratchet,
  which is itself protected, so it needs the label once.
- PHPStan adds about a minute to CI.
