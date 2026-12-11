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

- [X] T001 Read, as merged: `docs/reference/agent-operations/core.json` (and `repair.json` if present), `docs/reference/APPLICATION-SERVICES.md`, and, where merged, `includes/CLI/class-commands.php` and `includes/Abilities/class-registrar.php`. Check plan assumptions A1 (catalog shape, `input_schema.properties` on every operation; ten core operations, each with an ability name and a CLI path, `doctor` as `clicktrail/run-doctor`), A2 (`--url`, from WP-CLI's own source or documentation), A3 (flag naming) and A7 (`wp @<alias> <command>`, aliases in `wp-cli.yml`, `@all`, groups; same sources). Note the actual finding codes and the ids, abilities and CLI paths; where they differ from plan.md's per-skill table, the merged catalog wins and the difference is recorded in the PR. — no file
- [X] T002 Run `composer test`, `composer phpstan`, `composer phpcs`, `composer phpcompat`, `npm run smoke` and `npm run quality:ratchet` on the base and record the results. — no file

---

## Phase 2: Foundational - checker and fixtures (blocks every story)

Tests first. **All fail on base: `Agent_Skills_Checker` and `tests/fixtures/agent-skills/` do not exist.**

- [X] T003 Fixture catalog in the 040 shape: `get-status`, `list-conversions` (with `per_page` maximum 100 and `page`), `doctor` (ability `clicktrail/run-doctor`, CLI `doctor`), reserved `plan-repair`, `run-test`, `apply-repair`; a second file that supplies `plan-repair` as an available read-only operation. — `tests/fixtures/agent-skills/catalog/core.json`, `tests/fixtures/agent-skills/catalog/repair.json`
- [X] T004 Good fixture: a complete minimal skill (frontmatter with `license`, nine sections, a two-row Operations table with both surfaces on each row, the four canonical blocks, one marked planned reference, one aliased line `wp @<alias> clicktrail status --format=json` and one `--url=<site>` line) and the README fragment that holds its master blocks. — `tests/fixtures/agent-skills/good-minimal/SKILL.md`, `tests/fixtures/agent-skills/README.md`
- [X] T005 [P] Bad fixtures, each a copy of the good one with one fault, at least one directory per rule id of plan.md except `packaging.*` and `distribution.*` (dots written as dashes): `frontmatter-missing`, `frontmatter-syntax`, `frontmatter-name`, `frontmatter-description`, `frontmatter-license`, `frontmatter-metadata`, `sections-missing`, `sections-order`, `requirements-incomplete`, `operations-table`, `operations-mismatch`, `operations-not-readonly`, `operations-set`, `procedure-first-step`, `canonical-drift`, `ability-unknown`, `schema-unknown`, `cli-unknown`, `cli-alias` (`wp @all clicktrail status`), `planned-unmarked`, `cli-flag-unknown`, `forbidden-php-exec`, `forbidden-sql`, `forbidden-option`, `forbidden-file-edit`, `cli-foreign-command`. Variants for the prefixed forms (name cut at `--` gives the expected rule): `forbidden-php-exec--alias` (`wp @prod eval '…'`), `forbidden-sql--global-flag` (`wp --url=x db query "…"`), `forbidden-option--alias` (`wp @a option get siteurl`), `cli-foreign-command--alias` (`wp @prod plugin list`), `cli-flag-unknown--leading` (`wp --require=x.php clicktrail status`). `operations-not-readonly` needs a third catalog file with one non-readonly operation. — `tests/fixtures/agent-skills/bad-*/SKILL.md`, `tests/fixtures/agent-skills/catalog/mutating.json`
- [X] T006 Test cases against fixtures only: `test_bad_fixture_triggers_its_rule` (data provider over every `bad-*` directory; expected rule present with a line number greater than 0 where the rule is line-based, and no other rule for single-fault fixtures), `test_every_rule_has_a_fixture`, `test_prefixed_command_lines` (the variant fixtures and `cli-alias`, plus `normalise_wp_line()` against every row of plan.md's normalisation table), `test_good_fixture_passes_with_and_without_repair_provider`, the string half of `test_packaging_excludes_skills` (three inputs without the entries give the three `packaging.*` rules), the string half of `test_distribution_is_wired` (four inputs without the entries give the three `distribution.*` rules), and a `load_catalog()` case for malformed JSON (exception names the file). **Fails on base: class absent.** — `tests/unit/AgentSkillsContractTest.php`
- [X] T007 `Agent_Skills_Checker`: constants, `load_catalog()`, `parse_frontmatter()` (with `license`), `blocks()`, `normalise_wp_line()` exactly as plan.md's steps 1 to 4. — `tests/helpers/agent-skills-checker.php`
- [X] T008 `check_skill()`: frontmatter (`frontmatter.license` included), section, Requirements, Operations-table and first-step rules. — `tests/helpers/agent-skills-checker.php`
- [X] T009 `check_skill()`: reference rules (`ability.unknown`, `schema.unknown`, `cli.unknown`, `cli.alias`, `planned.unmarked`, `cli.flag_unknown` for flags after the path and for leading flags) with unit splitting (table row, list item, paragraph). Every rule reads the normalised line. — `tests/helpers/agent-skills-checker.php`
- [X] T010 `check_skill()`: `forbidden.*` on the raw text and on the normalised line; `cli.foreign_command` on the normalised line (any first token other than `clicktrail`); `canonical.drift`; `check_readme()` with the `rejects` section exemption; `check_packaging()`; `check_distribution()`. T006 green. — `tests/helpers/agent-skills-checker.php`

**Checkpoint**: the checker is proven on fixtures; no real skill exists yet.

---

## Phase 3: User Stories 1, 2, 3 and 4 - The contract on real files (P1)

Tests first. **All fail on base and after Phase 2: `skills/` does not exist.**

- [X] T011 [US1] [US6] Real-file cases: `test_skill_directories_are_exactly_the_nine`, `test_catalog_loads` (real `core.json`; fails, not skips, when absent; ten abilities and ten CLI paths), `test_real_skills_have_no_violations` (data provider over the nine names; message lists `file:line rule detail`), `test_available_rows_have_both_surfaces`, `test_readme_has_blocks_and_valid_references`, `test_renamed_operation_is_reported_in_every_skill`, `test_no_skill_uses_a_flag_above_bounds`. — `tests/unit/AgentSkillsContractTest.php`
- [X] T012 [US3] `skills/README.md`: purpose and limits, table of the nine skills (either surface is enough for each), where to get them (repository directory or `clicktrail-skills-<version>.zip` from the GitHub release) and install by copying a directory, reaching a site (local shell, operator-defined alias, `--url` on multisite; no connection flags), requirements (version range, `manage_options`, shell access, exposure off by default and the operator's decision), licence, the four canonical blocks between their markers with the exact text of plan.md (the extended `untrusted-data` and `hard-rules` blocks), the `rejects` section (prefixed forms included), how to change a skill, versioning. `test_readme_has_blocks_and_valid_references` green. — `skills/README.md`
- [X] T013 [P] [US4] `clicktrail-doctor`: operations per plan.md; procedure runs the doctor, groups findings by `source`, drills into at most one operation per source, orders delivery findings as `docs/guides/OPERATIONS-RUNBOOK.md` does; exit code 2 is a result; repair is plan only with the planned marker, diff handed to a person. — `skills/clicktrail-doctor/SKILL.md`
- [X] T014 [P] [US4] `clicktrail-audit`: one pass over the nine operations on whichever surface is in use, output grouped by basis (observed, configured, detected), list of what was not checked and why (errors and warnings, not the surface). — `skills/clicktrail-audit/SKILL.md`
- [X] T015 [P] [US4] `clicktrail-report`: window and model inputs, `rows_scanned`, `truncated` and `data.other` wording, the summary on either surface (`clicktrail/get-attribution-summary` or `wp clicktrail attribution summary`), the 5-page ceiling on `list-conversions`, order ids only on request and then only in the row listing, never in a summary; envelope strings quoted as data. — `skills/clicktrail-report/SKILL.md`
- [X] T016 [P] [US4] `clicktrail-verify`: a person performs the test action; the skill looks for runtime evidence newer than the stated time on `list-conversions`, `get-tracking-health` and `get-delivery-health`; two checks then "not observed"; `run-test` carries the planned marker. — `skills/clicktrail-verify/SKILL.md`

**Checkpoint**: four skills pass; the data provider still fails for the other five.

---

## Phase 4: User Story 6 - The remaining five skills (P2)

- [X] T017 [P] [US6] `clicktrail-install`: post-activation check (tables, DB version, compatibility), detected integrations and their capture state, forms without fields, consent configuration; a list of setup decisions for a person; planner marked planned. — `skills/clicktrail-install/SKILL.md`
- [X] T018 [P] [US6] `clicktrail-consent`: configuration evidence only, `consent.*` codes, what a person verifies in a browser (summarised from `docs/guides/CONSENT-DECISION-V1.md`), no compliance statement. — `skills/clicktrail-consent/SKILL.md`
- [X] T019 [P] [US6] `clicktrail-upgrade`: before and after snapshots around an update a person performs, comparison keys (plugin version, DB version, table readiness, finding codes added and removed, queue counts), stop on a new critical finding, no rollback. — `skills/clicktrail-upgrade/SKILL.md`
- [X] T020 [P] [US6] `clicktrail-woo`: stop when WooCommerce is not detected; HPOS from compatibility; order coverage with window and consent exclusion; purchase events in `list-conversions`; delivery health; no customer data. — `skills/clicktrail-woo/SKILL.md`
- [X] T021 [P] [US6] `clicktrail-agency`: aliases supplied by the operator (one per site, from the operator's own `wp-cli.yml`; only if A7 held at T001), 25-site ceiling with the rest reported as not checked, per site `wp @<alias> clicktrail status --format=json` as its surface check and then `doctor`, `compatibility` and `attribution summary` with the same alias, `--url=<site>` for multisite only (only if A2 held), `@all` and group aliases refused, one client connection per site on abilities, one report section per site with no cross-site values, failed sites listed as not checked. — `skills/clicktrail-agency/SKILL.md`
- [X] T022 [US1] [US2] [US3] [US4] Run the suite; fix every violation by rewording. Confirm by hand, for each skill, spec FR-008 (alias sentence in Requirements), FR-010 (first step), FR-012 (own stop conditions from plan.md's table) and FR-013 (Output), and that no skill has a branch for a missing surface. T011 green for all nine. — `skills/*/SKILL.md`

**Checkpoint**: `AgentSkillsContractTest` green except the packaging and distribution cases.

---

## Phase 5: User Story 5 - Packaging (P2)

- [X] T023 [US5] Real-file half of `test_packaging_excludes_skills`: `check_packaging()` on the three repository files returns no violation. **Fails on base and until T024: none of the three files mentions `skills`.** — `tests/unit/AgentSkillsContractTest.php`
- [X] T024 [US5] Add `skills/` under the "Internal docs" group of `.distignore`; add `'skills'` to `$excludeDirs` in `make-zip.ps1`; add `'skills'` to `$forbiddenRoots` in the package workflow (plan open question 2: move this one line to 048 if workflow edits are out of scope here, and drop the `packaging.package_yml` rule and fixture input with it). T023 green. — `.distignore`, `tools/release/make-zip.ps1`, `.github/workflows/package.yml`
- [X] T025 [US5] Run `npm run make-zip` once on POSIX, list the archive and confirm there is no `click-trail-handler/skills/` entry; record the command and result in the PR (spec SC-005). Delete the archive; nothing under `dist/` is committed. — no file

---

## Phase 6: User Story 5 - Distribution (P2)

- [X] T026 [US5] Real-file half of `test_distribution_is_wired`: `check_distribution()` on `package.json`, `RELEASING.md`, `README.en.md` and `README.pt-BR.md` returns no violation. **Fails on base and until T027 to T029: none of the four files names the skills archive.** — `tests/unit/AgentSkillsContractTest.php`
- [X] T027 [US5] `make-skills-zip.js` per plan.md "Skills archive" (version from `clicutcl.php`, fixed file set, error on any other entry under `skills/`, `zip -qr`, manifest check, `--list`, exit 1 on `win32`) and the `make-skills-zip` script entry. — `tools/release/make-skills-zip.js`, `package.json`
- [X] T028 [P] [US5] `RELEASING.md`: `dist/releases/VERSION/clicktrail-skills-VERSION.zip` in step 4, the same path as a second asset in the `gh release create` command of step 5, one sentence saying it is built with `npm run make-skills-zip` and is a GitHub asset only. No change to the WordPress.org steps. — `RELEASING.md`
- [X] T029 [P] [US5] "Agent skills" paragraph before "Repository Docs" in the English readme and the same paragraph under `## Skills para agentes` in the Portuguese one (spec FR-029): what the skills are, read-only instructions, not in the plugin zip, link to `skills/README.md`, link to the releases page with the asset name, "from 2.0.0". No MCP, `wp ability run` or change-applying claim. T026 green. — `README.en.md`, `README.pt-BR.md`
- [X] T030 [US5] Run `npm run make-skills-zip` once on POSIX, list the archive and confirm it holds exactly `clicktrail-skills/README.md`, `clicktrail-skills/LICENSE` and nine `clicktrail-skills/clicktrail-*/SKILL.md`; add a stray file under `skills/` in a scratch copy and confirm exit 1 with no archive; record both in the PR (spec SC-007). Delete the archive; nothing under `dist/` is committed. — no file

---

## Phase 7: Docs and polish

- [X] T031 [P] Reference doc for maintainers: where skills live, why they are not shipped in the plugin zip and how the skills archive is built and released, the file contract (frontmatter subset with `license`, sections, Operations table), the canonical blocks and their markers, WP-CLI line normalisation with the table of plan.md, every rule id with what triggers it, wording rules that avoid false positives (write "WP-CLI" for the tool, keep `wp` for command lines), the stated limit (a regex cannot prove intent), how to add or rename a skill, and what to update when the catalog changes. — `docs/reference/AGENT-SKILLS.md`
- [X] T032 [P] One line under `= Unreleased =`: the nine skills, that they are excluded from the WordPress.org package and offered as `clicktrail-skills-<version>.zip` on the GitHub release, and the test name. — `changelog.txt`
- [X] T033 PR description, no file edit: the lines 048 should add to `docs/architecture/CODE-MAP.md`, `docs/architecture/PLUGIN-OVERVIEW.md`, `docs/README.md` and `AGENTS.md` (new top-level `skills/`, `tools/release/make-skills-zip.js`, pointer to `skills/README.md` and `docs/reference/AGENT-SKILLS.md`); what 048 does at the cut (attach `clicktrail-skills-2.0.0.zip` per `RELEASING.md`, close its open question 3, re-check the readme paragraph against its evidence); the answers found at T001 for A1 to A3 and A7; the open questions of plan.md; that `clicktrail-migrate` was dropped and what would bring it back; a statement that no skill was run against a live site or a model in this slice. — no file
- [X] T034 Run `composer test`, `composer phpstan`, `composer phpcs`, `composer phpcompat`, `npm run smoke`, `npm run test:quality` and `npm run quality:ratchet`; compare with T002. `git diff --stat` shows only the files named in this document. — no file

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

## Implementation notes

Written by the implementing engineer, after the code. Where the code (040 as merged) and this spec disagreed, the code was followed; each case is listed here.

### What was run

- T002 / T034: PHPUnit (1931 tests on the base, 1992 with this slice; `AgentSkillsContractTest` adds 61 tests), phpcs, PHPStan, the quality ratchet (no gate loosened; test methods 1228 to 1243), `npm run smoke` and `npm run test:quality`, all green. `composer phpcompat` was not run (no `composer install` in the build environment); this slice adds no PHP under the paths it scans (`clicutcl.php uninstall.php includes/`), so CI's run covers nothing new.
- SC-001: with `skills/` moved away and the packaging and distribution edits stashed, the 14 real-file cases error and the packaging and distribution cases fail; the 44 fixture cases pass (they need only the checker).
- T025 / SC-005: `npm run make-zip` on Linux (rsync installed for the run) built `click-trail-handler-1.16.0.zip` with 778 entries and no `click-trail-handler/skills/`, `specs/`, `tests/`, `docs/` or `tools/` entry. The archive was deleted.
- T030 / SC-007: `npm run make-skills-zip` built `dist/clicktrail-skills-1.16.0.zip` with exactly `clicktrail-skills/README.md`, `clicktrail-skills/LICENSE` and the nine `clicktrail-skills/clicktrail-*/SKILL.md` (plus their directory entries). In a scratch copy, a stray `skills/clicktrail-doctor/run.sh` and a symlink `skills/extra.md` each gave exit 1 and no archive. The archive was deleted; nothing under `dist/` is committed.
- No skill was run against a live site, the Abilities API, a real `wp clicktrail` command (041 and 042 are not on this branch) or a model.

### T001: assumptions checked

- A1 holds with one difference: `core.json` lists ten operations, each with an ability name and a CLI path (`doctor` is `clicktrail/run-doctor`), and three reserved names (`plan-repair` with CLI `repair plan`, `run-test` and `apply-repair` with CLI `null`). `operations` is a list and `reserved` a list of `{ id, ability, cli, status }`, as plan.md says. **Input schemas carry no `minimum` / `maximum`** (040 notes: bounds live in the description and in `input_rules`, which is not exported). `load_catalog()` therefore reads an integer bound from `maximum` when present, else from the "1 to N" in the property description; `test_no_skill_uses_a_flag_above_bounds` uses that (`--per-page`/`--limit` and `--page` 100, `--days` 90).
- A2 holds: WP-CLI `php/config-spec.php` (main, read December 2026) defines `url` as "Pretend request came from given URL. In multisite, this argument is how the target site is specified." It also confirms `--require` and `--exec` load or run PHP.
- A3 follows 042's spec (FR-008): underscores as dashes, `--limit` for `per_page` when the schema has no `limit`; `--per-page` is accepted too. 042 is not on this branch, so flags are checked against `input_schema` only (tasks.md Notes).
- A7 holds: the WP-CLI config handbook defines aliases as top-level `@name` keys in `wp-cli.yml` (local path or SSH) and groups as an alias whose value lists aliases; `php/WP_CLI/Runner.php` registers `@all` automatically ("Run command against every registered alias") and runs the command for every alias through `run_alias_group()`. `clicktrail-agency` is written for aliases as planned.
- Finding codes used by the skills are the merged ones (040 notes): for example `integrations.detected_capture_off` (not `forms.capture_disabled`), `optimizer.flyingpress_delay`, `storage.table_not_ready` with a `table` context (no `delivery.queue_table_not_ready`).

### Checker decisions beyond plan.md

- `procedure.first_step` requires step 1 to name **both** `clicktrail/get-status` and a `wp clicktrail status` line. The rule table says "names neither"; the section contract ("step 1 names `clicktrail/get-status` and `wp clicktrail status`") and the no-single-surface decision say both. The stricter reading was taken; every skill meets it.
- `cli.unknown` also fires for a positional word after a resolved path (`wp clicktrail status foo`, a pipe written as its own token, prose after an unquoted command). This fails closed, like normalisation; skills keep commands in code spans. Shell syntax glued to a flag value (`--format=json|sh`, `--format=json;reboot`, `--url=$(id)`, `--format=json>/tmp/x`) is one token whose flag name is valid, so `cli.unknown` and `cli.flag_unknown` do not see it: the rule `cli.flag_value` (review fix) checks every `--flag=value` value on a `wp clicktrail` line, leading flags included, against `FLAG_VALUE_PATTERN`. Fixture `bad-cli-flag-value`; `test_flag_values_carry_no_shell_syntax` runs `|`, `;`, `&&`, `&`, `$(`, `>`, `<`, quotes, a backslash and a glob on `--format=`, `--url=` (both positions) and `--from=`.
- `operations.not_readonly` (review fix, FR-018/SEC-007) also fires outside the Operations table: on a `clicktrail/<ability>` reference or a resolved `wp clicktrail <path>` line whose operation is available and not `readonly`. A table row is reported once, by the table rule. Fixture `bad-operations-not-readonly--procedure` (catalog `mutating.json`); `test_mutating_operation_is_reported_outside_the_table`.
- The Operations table's CLI cell may be written `wp clicktrail <path>` (the skills do this, so the cell is also checked as a WP-CLI line) or as the bare path; `n/a` stands for `null`.
- `check_skill()` takes the expected operation set as an optional fifth argument (fixtures) and a file label as a sixth.
- Violations carry line 0 only for `sections.missing` and for `canonical.drift` when the block's section is absent; every other rule reports the offending line (frontmatter rules: the key's line, else 1).
- `check_readme()` blanks, inside the `rejects` section only, the forbidden text patterns and every WP-CLI line that does not normalise to `wp clicktrail`, then runs every reference rule over the whole file. A `wp clicktrail …` line inside `rejects` is still checked, so that section describes the `@all` and placeholder cases in words instead of writing `wp @all clicktrail status` or `wp clicktrail <path>`.
- Fixture variants beyond the six of FR-024: `cli-unknown--repair-apply`, `planned-unmarked--cli`, `cli-flag-unknown--exec`, `forbidden-sql--statement`, `forbidden-option--php`, `forbidden-file-edit--sed`, `cli-foreign-command--short-flag` (`wp -r x.php`), `cli-foreign-command--two-aliases` (`wp @a @b …`). `test_prefixed_command_lines` also runs `--skip-plugins`, `--user`, `--ssh`, `--fail-on`, `@ALL` and `@Prod.eu` (the last reports `cli.alias` and `forbidden.php_exec`). `tests/fixtures/agent-skills/malformed/broken.json` backs the malformed-JSON case.
- SC-004 is also asserted on the real skills: `test_real_skills_have_no_violations` re-runs each skill with the fixture `repair.json` added when no real `repair.json` exists.
- The fixture README's canonical blocks are short stand-ins, not copies of the real ones; the real blocks are only compared with the real skills.

### Skill decisions

- No skill lets a string from an envelope choose the next call. `clicktrail-doctor` drills down by finding-code prefix (`delivery.`, `tracking.`, `integrations.`, `consent.`, `compat.`/`cache.`/`optimizer.`/`call_tracking.`, `forms.`), at most once per area, instead of by `source` (a free string in the doctor schema) as plan.md worded it; `source` is used to group the report only. Form drill-downs call `inspect-form` once for all builders with `limit: 100` rather than per builder from a finding's `context` (context is untrusted per the canonical block). "Storage not ready" stop conditions key on `storage.table_not_ready` with severity critical (events tables) rather than on the `table` context.
- `clicktrail-audit` and `clicktrail-agency` stop (the site, in agency) on the first operation error, consistent with the canonical stop conditions; plan.md's "list of what was not checked" is the report of what was not run.
- `clicktrail-agency` keeps the surface check as step 1 (FR-010) and takes the site list in step 2; step 1 tells the agent to take the list first.
- `clicktrail-upgrade` says that `storage.db_version_behind` right after an update clears on the next request to the site (`Installer::maybe_upgrade()` runs from `Queue::register()` on every load), not only on an admin page load.
- `clicktrail-consent` summarises the browser checks from `docs/guides/CONSENT-DECISION-V1.md` and the runbook; that guide has no step list of its own, so the four checks were written for this skill.

### T033 hand-over (no PR was opened in this run)

- Lines 048 should add: `docs/architecture/CODE-MAP.md` and `docs/architecture/PLUGIN-OVERVIEW.md` (new top-level `skills/`, not shipped; `tools/release/make-skills-zip.js`), `docs/README.md` (pointer to `skills/README.md` and `docs/reference/AGENT-SKILLS.md`), `AGENTS.md` repository map (`skills/`: agent skills, repository-distributed, checked by `AgentSkillsContractTest`).
- At the 2.0.0 cut 048 builds and attaches `clicktrail-skills-2.0.0.zip` per `RELEASING.md`, closes its open question 3, re-checks the readme paragraphs against its evidence, removes "not yet available" markers that are no longer true, and re-runs the test with 041, 042 and 044 merged. Open questions 1 (lower bound against `CLICUTCL_VERSION`), 2 (kept: `package.yml` was edited here) and 7 (no Windows twin of the archive script) stay open.
- `clicktrail-migrate` was dropped; it returns when `get-compatibility` reports other attribution plugins.
- `.phpunit.result.cache` is tracked in git and rewritten by every local PHPUnit run; it was restored before each commit.

### QA pass

An independent QA pass checked every FR and SC against the diff and the tests, added tests where an FR had none, and fixed two defects in the checker. No skill changed; `skills/README.md` and `docs/reference/AGENT-SKILLS.md` list the new patterns.

- **Defect: an unclosed `rejects` section exempted the rest of `skills/README.md`.** `check_readme()` started blanking forbidden tokens at `<!-- clicktrail:rejects -->` and stopped only at the closing marker, so deleting that marker exempted everything after it. The section is now exempt only when a closing marker follows. Test: `test_readme_rejects_section_must_be_closed`.
- **Defect: executable forms outside `wp` passed (FR-019, FR-020, SEC-002, SEC-009).** `php -r '…'`, `php wp-cli.phar eval …`, `wp-cli plugin list`, `mysql -e '…'` and `curl …` / `wget …` produced no violation, because the forbidden rules read only `wp` lines and PHP or SQL source tokens. `forbidden.php_exec` now also matches the PHP binary followed by an option or a `.php`/`.phar` argument and lower-case `wp-cli`/`wp-cli.phar` followed by a word; `forbidden.sql` matches lower-case `mysql`, `mariadb` or `mysqldump` followed by an option or `<`; a new rule `forbidden.http` (`curl`, `wget`, `Invoke-WebRequest`, `Invoke-RestMethod`) enforces SEC-009, which had no rule. The lower-case command patterns are case-sensitive so that prose ("WP-CLI commands", "MySQL") does not match. Fixtures: `bad-forbidden-http`, `bad-forbidden-http--powershell`, `bad-forbidden-php-exec--php-cli`, `--phar`, `--wp-cli-binary`, `bad-forbidden-sql--client`. This adds a rule id to plan.md's table (33 rules).
- New tests for FRs that had none or only an indirect one: `test_input_values_match_the_schema` (values, not only names, of FR-017 flags and ability inputs), `test_cited_fields_and_codes_exist` (US3: the `data.` paths and finding codes the skills key on exist), `test_canonical_masters_carry_the_required_content` (US3 scenarios 1 to 3, US4 scenario 4, SEC-005 to SEC-009: the masters could be weakened without any test noticing, since the skills are only compared with them), `test_requirements_output_and_skill_specific_conditions` (FR-008 beyond the range and `manage_options`, FR-012 per-skill conditions, FR-013, US4 scenario 5, US6 scenario 3, and the edge cases: WooCommerce absent, WordPress before 6.9, multisite `--url`, the 25-site, 90-day and 5-page ceilings, order ids only on request), `test_skills_archive_script` (FR-027 behaviour: name from `CLICUTCL_VERSION`, exact entries, byte-identical content, exit 1 and no archive on a script, a stray file, a nested or unknown directory, a symlink, a missing `SKILL.md` or an unreadable version). The archive test runs `node` and `zip` on a temporary copy; the PHPUnit job on `ubuntu-latest` has both.
- Proof that they bite, in a scratch copy (never committed): with the checker of `d04d572` the six new fixtures, `test_every_rule_has_a_fixture` and `test_readme_rejects_section_must_be_closed` fail; with `--group-by=source_medum` in a skill, `data.woocommerce.hpos_mode`, `tracking.order_coverage_low` renamed under `includes/`, the WooCommerce stop condition removed, the Output "window" line removed, "HTTP requests" dropped from the hard-rules master, and the archive script's stray-file check disabled, the matching new test fails each time.
- FR-003 checked by diff: the 046 commits touch nothing under `includes/`, `clicutcl.php`, `.claude/`, `tests/bootstrap.php` or `readme.txt`, and no existing test file.
- Not covered by a test (and why): SC-005 and SC-007 are one-off runs recorded above; FR-029's wording beyond the heading, links and the absence of MCP claims is checked by review; a paraphrased unsafe instruction still needs review (Limits in `docs/reference/AGENT-SKILLS.md`).

