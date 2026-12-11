# AGENTS.md

Repo-neutral guidance for AI coding agents working in ClickTrail.

## Purpose

Use this file as the first stop for planning, review, and implementation work in this repository.

It defines:

- the documentation map
- the source of truth for each subject
- when docs must be updated
- safe defaults for review and planning

`CLAUDE.md` is only a tool-specific adapter. Repo truth lives here.

## Repository Map

- `README.md`: short GitHub landing page
- `README.en.md`: canonical product readme
- `README.pt-BR.md`: Portuguese product readme
- `readme.txt`: WordPress.org readme
- `docs/README.md`: engineering index by task
- `docs/architecture/`: runtime, storage, event flow, file map
- `docs/reference/`: routes, hooks, integrations
- `docs/guides/`: admin IA, security, operations, quality
- `docs/adr/`: accepted architectural and engineering decisions
- `specs/`: feature requirements (Spec Kit)
- `tests/`, `tools/qa/`: executable behaviour contracts
- `phpcs.xml.dist`, `phpstan.neon.dist`, `.github/workflows/`: enforced code rules and gates
- `.github/PULL_REQUEST_TEMPLATE.md`: PR checklist
- `tools/qa/e2e/`: throwaway-WordPress E2E harness (`README.md`) and dated runtime evidence (`EVIDENCE-*.md`)
- `tools/qa/playground/`: WordPress Playground compatibility lab (`README.md`, `docs/reference/COMPATIBILITY-LAB.md`)
- `skills/`: `clicktrail-*` agent skills for the read-only operations (`docs/reference/AGENT-SKILLS.md`); not in the plugin zip

## Documentation Ownership

- Product positioning and supported-value messaging:
  - `README.en.md`
  - `README.pt-BR.md`
  - `readme.txt`
- Admin IA, settings layout, and option mapping:
  - `docs/guides/SETTINGS-AND-ADMIN.md`
- Runtime architecture and boot flow:
  - `docs/architecture/PLUGIN-OVERVIEW.md`
  - `docs/architecture/CODE-MAP.md`
- API, routes, and auth surface:
  - `docs/reference/REST-API.md`
  - `docs/reference/HOOKS-REFERENCE.md`
- Storage, cookies, queue, and persistence:
  - `docs/architecture/DATA-MODEL.md`
- Integrations, providers, adapters, and supported surfaces:
  - `docs/reference/INTEGRATIONS.md`
- Cached-HTML privacy (form-field render and submit rules) and its opt-in filter:
  - `docs/guides/SECURITY-PRIVACY.md`
  - `docs/reference/HOOKS-REFERENCE.md`
- Operations, diagnostics, and failure handling:
  - `docs/guides/OPERATIONS-RUNBOOK.md`
- Runtime evidence for adapter, consent and optimizer behaviour (what ran, versions, what did not):
  - `tools/qa/e2e/EVIDENCE-*.md` (newest date wins)
- Current maintenance posture and cleanup hotspots:
  - `docs/guides/CODE-QUALITY.md`
- Voice, claim wording, WordPress.org readme limits, and in-product copy:
  - `docs/guides/COPY-AND-VOICE-GUIDE.md` (claim rules stay in section 4 of
    `docs/guides/COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md`)

## Docs Update Triggers

- Admin or settings changes:
  - update `docs/guides/SETTINGS-AND-ADMIN.md`
  - update relevant readme copy if user-facing
- API, webhook, or auth changes:
  - update `docs/reference/REST-API.md`
  - update `docs/reference/HOOKS-REFERENCE.md`
- Storage, cookie, queue, or retention changes:
  - update `docs/architecture/DATA-MODEL.md`
  - update `docs/guides/SECURITY-PRIVACY.md`
  - update `docs/guides/OPERATIONS-RUNBOOK.md`
- Integration behavior changes:
  - update `docs/reference/INTEGRATIONS.md`
  - update product readmes when claims or support levels change
- Public copy changes (readme title, short description, changelog wording, admin text) or a new
  runtime evidence run:
  - follow `docs/guides/COPY-AND-VOICE-GUIDE.md`
  - keep the lists in "What we have tested" (what ran, what has not) the same in `readme.txt`,
    `README.md`, `README.en.md` and `README.pt-BR.md`
  - log title, short description or tag changes as an experiment in `ROADMAP.md`
- Architecture, bootstrap, or file-layout changes:
  - update `docs/architecture/PLUGIN-OVERVIEW.md`
  - update `docs/architecture/CODE-MAP.md`
- Quality, cleanup, or dead-code changes that affect repo posture:
  - update `docs/guides/CODE-QUALITY.md`
- Quality-gate changes (new check, new metric, changed threshold):
  - update or add an ADR under `docs/adr/`
  - update the Quality Gates section below

## Safe Defaults for Agents

- Prefer existing canonical docs over guessing from stale comments or screenshots.
- When reviewing, prioritize runtime correctness, regressions, maintenance risk, and docs drift.
- When planning, leave one clear source of truth per subject instead of duplicating explanations across files.
- Keep deep technical docs in English.
- Keep contributor entry docs and product entry docs aligned across English and Portuguese.
- Do not treat redirect stubs as canonical docs.

## Quality Gates

Rules here are enforced in CI where a check can express them (`.github/workflows/quality-gates.yml`,
`docs/adr/0001-enforceable-quality-gates.md`). Prose only covers what no check can.

- A failing check means the change is wrong until shown otherwise. Fix the implementation; do not
  weaken the gate.
- Never make a check pass by loosening it: no new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`,
  PHPStan baseline entries or `ignoreErrors` rules, `markTestSkipped`, deleted or weakened assertions,
  lowered PHPStan level, phpcs exclusions, `continue-on-error`, or CI steps removed.
  `tools/qa/quality-ratchet.js` compares these with the base commit and fails when any grows.
- Do not edit a spec, test expectation or fixture to match an implementation unless the requirement
  itself changed, and say so in the PR.
- A justified exception goes in the PR description under "Quality exception": what, why, and when it
  can be removed. A maintainer reads it and applies the `quality-exception` label. Agents never apply
  that label.
- Bug fixes include a test that fails on the base commit. CI reports this for new test files
  ("New tests on base").
- Fixing a baselined PHPStan error means removing its baseline entry in the same change (PHPStan fails
  on unmatched entries), so the baseline only shrinks.

## Comment Policy

Comments explain what the code cannot: a non-obvious requirement, a limitation of an external API
(name the version or source read), a security or privacy invariant, a non-trivial algorithm, a verified
compatibility constraint, or a public contract (docblocks). An issue number is fine as a pointer to the
requirement.

Avoid comments that restate the code, narrate history (that belongs in the commit or PR), justify a
workaround, or tell future agents to preserve behaviour nobody has verified. A sleep, timer or retry
that hides a race is a bug to fix with a real readiness signal, not a comment.

## Handling Corrections

Classify a correction before turning it into a rule:

- local bug: fix it with a test; no new rule
- feature requirement: the spec under `specs/`
- architectural invariant: a test, a PHPStan or phpcs rule, or an ADR under `docs/adr/`
- general engineering policy: this file, and only when no check can express it

Prefer adding an executable check over adding prose here.

## Refactoring

- A broad request to clean up or untangle code starts as an audit: report findings and propose
  slices before editing.
- One slice, one falsifiable claim (for example "move X behind Y without changing Z"), with tests that
  pin current behaviour in place before code moves.
- "Unused" is a hypothesis in WordPress: hooks, filters, AJAX actions, REST routes, shortcodes, cron
  events, `uninstall.php` and templates call code by name. Search for the string before deleting.
- Stop when the slice is verified. Record remaining debt instead of absorbing it into the same change.
- The full method (modes, evidence rules, risk classes, templates and read-only helper scripts) is
  `.claude/skills/untangle-production-codebase/SKILL.md`. Agents without skill support can read it
  directly.

## Review Defaults

- Findings first, ordered by severity.
- Include file references for concrete issues.
- Call out missing tests or validation gaps explicitly.
- If implementation changed the public behavior, verify the matching docs were updated.
