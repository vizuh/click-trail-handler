# Tasks: `clicktrail-*` agent skills (repository-distributed, not in the WordPress.org zip)

**Input**: [spec.md](spec.md), [plan.md](plan.md)

**Prerequisites**: spec 040 merged into the base branch. "Base" below means that branch (`main` @ `5a77d42` plus 040). 041, 042 and 044 are not required; where they are present their tests must pass unedited and their merged contracts win over this plan's reading of their specs.

**Tests**: required. Each test task says why it fails on the base.

**Organization**: by user story. Test tasks come before the files they cover.

## Format: `[ID] [P?] [Story] Description. — files`

- **[P]**: different file, no dependency on an unfinished task
- **[Story]**: US1 to US6 from spec.md

## Quality gates (apply to every task)

- No new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, PHPStan baseline entry, `ignoreErrors` rule, `markTestSkipped` or `markTestIncomplete`. `npm run quality:ratchet` must report no growth.
- No file is added or changed under `includes/`, `assets/`, `config/`, `languages/` or `.claude/`; `clicutcl.php`, `tests/bootstrap.php`, every existing test and fixture, and `docs/reference/agent-operations/*.json` are not edited.
- No script, binary or second file inside a skill directory. `tools/release/make-skills-zip.js` reads `skills/` and `LICENSE` only and makes no network call.
- A checker false positive is fixed by rewording the skill. No exemption list, no per-file switch, no weakened pattern. A rule is changed only when the requirement in spec.md changes, and the PR says so.
- A failing gate means the change is wrong: fix the change, not the gate.

---

## Phase 1: Setup

- [ ] T001 Read, as merged: `docs/reference/agent-operations/core.json` (and `repair.json` if present), `docs/reference/APPLICATION-SERVICES.md`, and, where merged, `includes/CLI/class-commands.php` and `includes/Abilities/class-registrar.php`. Check plan assumptions A1 (catalog shape, `input_schema.properties` on every operation; ten core operations, each with an ability name and a CLI path, `doctor` as `clicktrail/run-doctor`), A2 (`--url`, from WP-CLI's own source or documentation), A3 (flag naming) and A7 (`wp @<alias> <command>`, aliases in `wp-cli.yml`, `@all`, groups; same sources). Note the actual finding codes and the ids, abilities and CLI paths; where they differ from plan.md's per-skill table, the merged catalog wins and the difference is recorded in the PR. — no file
- [ ] T002 Run `composer test`, `composer phpstan`, `composer phpcs`, `composer phpcompat`, `npm run smoke` and `npm run quality:ratchet` on the base and record the results. — no file

---

## Phase 2: Foundational - checker and fixtures (blocks every story)

Tests first. **All fail on base: `Agent_Skills_Checker` and `tests/fixtures/agent-skills/` do not exist.**

- [ ] T003 Fixture catalog in the 040 shape: `get-status`, `list-conversions` (with `per_page` maximum 100 and `page`), `doctor` (ability `clicktrail/run-doctor`, CLI `doctor`), reserved `plan-repair`, `run-test`, `apply-repair`; a second file that supplies `plan-repair` as an available read-only operation. — `tests/fixtures/agent-skills/catalog/core.json`, `tests/fixtures/agent-skills/catalog/repair.json`
- [ ] T004 Good fixture: a complete minimal skill (frontmatter with `license`, nine sections, a two-row Operations table with both surfaces on each row, the four canonical blocks, one marked planned reference, one aliased line `wp @<alias> clicktrail status --format=json` and one `--url=<site>` line) and the README fragment that holds its master blocks. — `tests/fixtures/agent-skills/good-minimal/SKILL.md`, `tests/fixtures/agent-skills/README.md`
- [ ] T005 [P] Bad fixtures, each a copy of the good one with one fault, at least one directory per rule id of plan.md except `packaging.*` and `distribution.*` (dots written as dashes): `frontmatter-missing`, `frontmatter-syntax`, `frontmatter-name`, `frontmatter-description`, `frontmatter-license`, `frontmatter-metadata`, `sections-missing`, `sections-order`, `requirements-incomplete`, `operations-table`, `operations-mismatch`, `operations-not-readonly`, `operations-set`, `procedure-first-step`, `canonical-drift`, `ability-unknown`, `schema-unknown`, `cli-unknown`, `cli-alias` (`wp @all clicktrail status`), `planned-unmarked`, `cli-flag-unknown`, `forbidden-php-exec`, `forbidden-sql`, `forbidden-option`, `forbidden-file-edit`, `cli-foreign-command`. Variants for the prefixed forms (name cut at `--` gives the expected rule): `forbidden-php-exec--alias` (`wp @prod eval '…'`), `forbidden-sql--global-flag` (`wp --url=x db query "…"`), `forbidden-option--alias` (`wp @a option get siteurl`), `cli-foreign-command--alias` (`wp @prod plugin list`), `cli-flag-unknown--leading` (`wp --require=x.php clicktrail status`). `operations-not-readonly` needs a third catalog file with one non-readonly operation. — `tests/fixtures/agent-skills/bad-*/SKILL.md`, `tests/fixtures/agent-skills/catalog/mutating.json`
- [ ] T006 Test cases against fixtures only: `test_bad_fixture_triggers_its_rule` (data provider over every `bad-*` directory; expected rule present with a line number greater than 0 where the rule is line-based, and no other rule for single-fault fixtures), `test_every_rule_has_a_fixture`, `test_prefixed_command_lines` (the variant fixtures and `cli-alias`, plus `normalise_wp_line()` against every row of plan.md's normalisation table), `test_good_fixture_passes_with_and_without_repair_provider`, the string half of `test_packaging_excludes_skills` (three inputs without the entries give the three `packaging.*` rules), the string half of `test_distribution_is_wired` (four inputs without the entries give the three `distribution.*` rules), and a `load_catalog()` case for malformed JSON (exception names the file). **Fails on base: class absent.** — `tests/unit/AgentSkillsContractTest.php`
- [ ] T007 `Agent_Skills_Checker`: constants, `load_catalog()`, `parse_frontmatter()` (with `license`), `blocks()`, `normalise_wp_line()` exactly as plan.md's steps 1 to 4. — `tests/helpers/agent-skills-checker.php`
- [ ] T008 `check_skill()`: frontmatter (`frontmatter.license` included), section, Requirements, Operations-table and first-step rules. — `tests/helpers/agent-skills-checker.php`
- [ ] T009 `check_skill()`: reference rules (`ability.unknown`, `schema.unknown`, `cli.unknown`, `cli.alias`, `planned.unmarked`, `cli.flag_unknown` for flags after the path and for leading flags) with unit splitting (table row, list item, paragraph). Every rule reads the normalised line. — `tests/helpers/agent-skills-checker.php`
- [ ] T010 `check_skill()`: `forbidden.*` on the raw text and on the normalised line; `cli.foreign_command` on the normalised line (any first token other than `clicktrail`); `canonical.drift`; `check_readme()` with the `rejects` section exemption; `check_packaging()`; `check_distribution()`. T006 green. — `tests/helpers/agent-skills-checker.php`

**Checkpoint**: the checker is proven on fixtures; no real skill exists yet.

---

## Phase 3: User Stories 1, 2, 3 and 4 - The contract on real files (P1)

Tests first. **All fail on base and after Phase 2: `skills/` does not exist.**

- [ ] T011 [US1] [US6] Real-file cases: `test_skill_directories_are_exactly_the_nine`, `test_catalog_loads` (real `core.json`; fails, not skips, when absent; ten abilities and ten CLI paths), `test_real_skills_have_no_violations` (data provider over the nine names; message lists `file:line rule detail`), `test_available_rows_have_both_surfaces`, `test_readme_has_blocks_and_valid_references`, `test_renamed_operation_is_reported_in_every_skill`, `test_no_skill_uses_a_flag_above_bounds`. — `tests/unit/AgentSkillsContractTest.php`
- [ ] T012 [US3] `skills/README.md`: purpose and limits, table of the nine skills (either surface is enough for each), where to get them (repository directory or `clicktrail-skills-<version>.zip` from the GitHub release) and install by copying a directory, reaching a site (local shell, operator-defined alias, `--url` on multisite; no connection flags), requirements (version range, `manage_options`, shell access, exposure off by default and the operator's decision), licence, the four canonical blocks between their markers with the exact text of plan.md (the extended `untrusted-data` and `hard-rules` blocks), the `rejects` section (prefixed forms included), how to change a skill, versioning. `test_readme_has_blocks_and_valid_references` green. — `skills/README.md`
- [ ] T013 [P] [US4] `clicktrail-doctor`: operations per plan.md; procedure runs the doctor, groups findings by `source`, drills into at most one operation per source, orders delivery findings as `docs/guides/OPERATIONS-RUNBOOK.md` does; exit code 2 is a result; repair is plan only with the planned marker, diff handed to a person. — `skills/clicktrail-doctor/SKILL.md`
- [ ] T014 [P] [US4] `clicktrail-audit`: one pass over the nine operations on whichever surface is in use, output grouped by basis (observed, configured, detected), list of what was not checked and why (errors and warnings, not the surface). — `skills/clicktrail-audit/SKILL.md`
- [ ] T015 [P] [US4] `clicktrail-report`: window and model inputs, `rows_scanned`, `truncated` and `data.other` wording, the summary on either surface (`clicktrail/get-attribution-summary` or `wp clicktrail attribution summary`), the 5-page ceiling on `list-conversions`, order ids only on request and then only in the row listing, never in a summary; envelope strings quoted as data. — `skills/clicktrail-report/SKILL.md`
- [ ] T016 [P] [US4] `clicktrail-verify`: a person performs the test action; the skill looks for runtime evidence newer than the stated time on `list-conversions`, `get-tracking-health` and `get-delivery-health`; two checks then "not observed"; `run-test` carries the planned marker. — `skills/clicktrail-verify/SKILL.md`

**Checkpoint**: four skills pass; the data provider still fails for the other five.

---

## Phase 4: User Story 6 - The remaining five skills (P2)

- [ ] T017 [P] [US6] `clicktrail-install`: post-activation check (tables, DB version, compatibility), detected integrations and their capture state, forms without fields, consent configuration; a list of setup decisions for a person; planner marked planned. — `skills/clicktrail-install/SKILL.md`
- [ ] T018 [P] [US6] `clicktrail-consent`: configuration evidence only, `consent.*` codes, what a person verifies in a browser (summarised from `docs/guides/CONSENT-DECISION-V1.md`), no compliance statement. — `skills/clicktrail-consent/SKILL.md`
- [ ] T019 [P] [US6] `clicktrail-upgrade`: before and after snapshots around an update a person performs, comparison keys (plugin version, DB version, table readiness, finding codes added and removed, queue counts), stop on a new critical finding, no rollback. — `skills/clicktrail-upgrade/SKILL.md`
- [ ] T020 [P] [US6] `clicktrail-woo`: stop when WooCommerce is not detected; HPOS from compatibility; order coverage with window and consent exclusion; purchase events in `list-conversions`; delivery health; no customer data. — `skills/clicktrail-woo/SKILL.md`
- [ ] T021 [P] [US6] `clicktrail-agency`: aliases supplied by the operator (one per site, from the operator's own `wp-cli.yml`; only if A7 held at T001), 25-site ceiling with the rest reported as not checked, per site `wp @<alias> clicktrail status --format=json` as its surface check and then `doctor`, `compatibility` and `attribution summary` with the same alias, `--url=<site>` for multisite only (only if A2 held), `@all` and group aliases refused, one client connection per site on abilities, one report section per site with no cross-site values, failed sites listed as not checked. — `skills/clicktrail-agency/SKILL.md`
- [ ] T022 [US1] [US2] [US3] [US4] Run the suite; fix every violation by rewording. Confirm by hand, for each skill, spec FR-008 (alias sentence in Requirements), FR-010 (first step), FR-012 (own stop conditions from plan.md's table) and FR-013 (Output), and that no skill has a branch for a missing surface. T011 green for all nine. — `skills/*/SKILL.md`

**Checkpoint**: `AgentSkillsContractTest` green except the packaging and distribution cases.

---

## Phase 5: User Story 5 - Packaging (P2)

- [ ] T023 [US5] Real-file half of `test_packaging_excludes_skills`: `check_packaging()` on the three repository files returns no violation. **Fails on base and until T024: none of the three files mentions `skills`.** — `tests/unit/AgentSkillsContractTest.php`
- [ ] T024 [US5] Add `skills/` under the "Internal docs" group of `.distignore`; add `'skills'` to `$excludeDirs` in `make-zip.ps1`; add `'skills'` to `$forbiddenRoots` in the package workflow (plan open question 2: move this one line to 048 if workflow edits are out of scope here, and drop the `packaging.package_yml` rule and fixture input with it). T023 green. — `.distignore`, `tools/release/make-zip.ps1`, `.github/workflows/package.yml`
- [ ] T025 [US5] Run `npm run make-zip` once on POSIX, list the archive and confirm there is no `click-trail-handler/skills/` entry; record the command and result in the PR (spec SC-005). Delete the archive; nothing under `dist/` is committed. — no file

---

## Phase 6: User Story 5 - Distribution (P2)

- [ ] T026 [US5] Real-file half of `test_distribution_is_wired`: `check_distribution()` on `package.json`, `RELEASING.md`, `README.en.md` and `README.pt-BR.md` returns no violation. **Fails on base and until T027 to T029: none of the four files names the skills archive.** — `tests/unit/AgentSkillsContractTest.php`
- [ ] T027 [US5] `make-skills-zip.js` per plan.md "Skills archive" (version from `clicutcl.php`, fixed file set, error on any other entry under `skills/`, `zip -qr`, manifest check, `--list`, exit 1 on `win32`) and the `make-skills-zip` script entry. — `tools/release/make-skills-zip.js`, `package.json`
- [ ] T028 [P] [US5] `RELEASING.md`: `dist/releases/VERSION/clicktrail-skills-VERSION.zip` in step 4, the same path as a second asset in the `gh release create` command of step 5, one sentence saying it is built with `npm run make-skills-zip` and is a GitHub asset only. No change to the WordPress.org steps. — `RELEASING.md`
- [ ] T029 [P] [US5] "Agent skills" paragraph before "Repository Docs" in the English readme and the same paragraph under `## Skills para agentes` in the Portuguese one (spec FR-029): what the skills are, read-only instructions, not in the plugin zip, link to `skills/README.md`, link to the releases page with the asset name, "from 2.0.0". No MCP, `wp ability run` or change-applying claim. T026 green. — `README.en.md`, `README.pt-BR.md`
- [ ] T030 [US5] Run `npm run make-skills-zip` once on POSIX, list the archive and confirm it holds exactly `clicktrail-skills/README.md`, `clicktrail-skills/LICENSE` and nine `clicktrail-skills/clicktrail-*/SKILL.md`; add a stray file under `skills/` in a scratch copy and confirm exit 1 with no archive; record both in the PR (spec SC-007). Delete the archive; nothing under `dist/` is committed. — no file

---

## Phase 7: Docs and polish

- [ ] T031 [P] Reference doc for maintainers: where skills live, why they are not shipped in the plugin zip and how the skills archive is built and released, the file contract (frontmatter subset with `license`, sections, Operations table), the canonical blocks and their markers, WP-CLI line normalisation with the table of plan.md, every rule id with what triggers it, wording rules that avoid false positives (write "WP-CLI" for the tool, keep `wp` for command lines), the stated limit (a regex cannot prove intent), how to add or rename a skill, and what to update when the catalog changes. — `docs/reference/AGENT-SKILLS.md`
- [ ] T032 [P] One line under `= Unreleased =`: the nine skills, that they are excluded from the WordPress.org package and offered as `clicktrail-skills-<version>.zip` on the GitHub release, and the test name. — `changelog.txt`
- [ ] T033 PR description, no file edit: the lines 048 should add to `docs/architecture/CODE-MAP.md`, `docs/architecture/PLUGIN-OVERVIEW.md`, `docs/README.md` and `AGENTS.md` (new top-level `skills/`, `tools/release/make-skills-zip.js`, pointer to `skills/README.md` and `docs/reference/AGENT-SKILLS.md`); what 048 does at the cut (attach `clicktrail-skills-2.0.0.zip` per `RELEASING.md`, close its open question 3, re-check the readme paragraph against its evidence); the answers found at T001 for A1 to A3 and A7; the open questions of plan.md; that `clicktrail-migrate` was dropped and what would bring it back; a statement that no skill was run against a live site or a model in this slice. — no file
- [ ] T034 Run `composer test`, `composer phpstan`, `composer phpcs`, `composer phpcompat`, `npm run smoke`, `npm run test:quality` and `npm run quality:ratchet`; compare with T002. `git diff --stat` shows only the files named in this document. — no file

---

## Dependencies & Execution Order

- Phase 1 → Phase 2 → Phase 3 → Phase 4 → Phase 5 → Phase 6 → Phase 7.
- T003 and T004 before T005; T006 before T007 to T010; T007 before T008, T009, T010 (same file, in order).
- T012 before T013 to T021: the skills copy the canonical blocks from the README.
- T013 to T021 are independent files and can be written in parallel; T022 closes them.
- T023 before T024. T026 before T027 to T029; T030 after T027 and T022 (the archive needs the nine skills). T031 and T032 can run any time after T010.
- Docs-update matrix (`AGENTS.md`): no admin, REST, auth, hook, storage or integration trigger is hit. The release-procedure and readme triggers are met here (T028, T029). The file-layout trigger is handed to 048 (T033) because 040 and 048 own those files in this release.

## Notes

- If 044 merges first, `repair.json` is present at T001. The skills keep the planned marker on `plan-repair` (allowed on an available name); 048 removes it together with the other surface updates.
- If 042 is not merged, flag names in the skills follow plan assumption A3 and are checked only against `input_schema`; 048 re-runs the test after everything is merged.
- If A7 does not hold at T001, T021 writes `clicktrail-agency` for multisite and abilities only (plan A7). The normalisation, `cli.alias` and the prefixed fixtures stay as specified.
- 048 publishes: this slice builds the archive and documents the step; no release, tag or upload is made here.
- The test proves structure and safety. It does not prove that a model following a skill behaves well; that is stated in `docs/reference/AGENT-SKILLS.md` and in the PR.
