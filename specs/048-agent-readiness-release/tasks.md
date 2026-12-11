---

description: "Task list for 048-agent-readiness-release"
---

# Tasks: Cross-surface parity gate and 2.0.0 release integration

**Input**: Design documents from `/specs/048-agent-readiness-release/`

**Prerequisites**: plan.md, spec.md; per pull request as listed under "Delivery"

**Tests**: required. Each test task says what makes it fail before the task that follows it, or says plainly that it is a gate over already-merged code.

**Organization**: four pull requests, each green on its own. Task ids carry the PR letter (`A01` is the first task of 048a). The ids of the first draft (T001 to T061) are not kept; where another spec cites one, the mapping is in "Notes".

## Delivery

| PR | Branch | Stories | Tasks | Needs merged before it starts |
|---|---|---|---|---|
| **048a** parity gate | `048a-surface-parity` | US1 | A01 to A14 | 041, 042, 044 |
| **048b** abilities toggle | `048b-abilities-toggle` | US3 | B01 to B11 | 041 |
| **048c** real-site evidence | `048c-real-site-evidence` | US2, US5, US7 | C01 to C20 | 041, 042, 044 |
| **048d** release cut | `048d-release-2.0.0` | US4, US6 | D01 to D23 | 048a, 048b, 048c, 043; and whichever of 045, 046, 047 ship |

048a, 048b and 048c do not depend on each other. Recommended order: 048b directly behind 041 (the flag should not stay without a control), then 048a, then 048c.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: different file, no dependency on an unfinished task
- **[Story]**: US1 to US7 from spec.md
- Paths are relative to the repository root

## Quality gates (apply to every task)

- No new `phpcs:ignore` / `phpcs:disable` in `clicutcl.php`, `uninstall.php` or `includes/`; no `@phpstan-ignore`; no new `phpstan-baseline.neon` entry or `ignoreErrors` rule; no `markTestSkipped` / `markTestIncomplete`; no weakened or deleted assertion in an existing test; no `continue-on-error` in a workflow.
- Do not edit any file under `includes/Services/`, `includes/Abilities/` or `includes/CLI/`, `tests/bootstrap.php`, `phpstan.neon.dist`, anything under `tools/qa/playground/`, or any existing test file other than the one assertion added to `tests/unit/AgentSkillsContractTest.php` (D05, only if 046 shipped).
- A parity or real-site failure caused by 040 to 047 code is fixed in a separate commit whose message names the owning slice, with that slice's tests re-run. The gate is not adjusted to pass.
- No claim about WordPress, WP-CLI, REST, upgrading, `wp ability` or MCP goes into any file before the run that shows it (048c).
- A failing gate means the change is wrong: fix the code, not the gate.

---

## 048a - Parity gate (User Story 1, Priority P1)

**Goal**: `tests/unit/AgentSurfaceParityTest.php` as designed in plan.md "Parity test design".

**Independent Test**: `vendor/bin/phpunit tests/unit/AgentSurfaceParityTest.php`.

This file is a gate over merged code. On a correct base its tests pass as soon as they are written; A13 shows they can fail. Any test that fails here on first run is a real cross-slice defect: fix it per the quality gates above before continuing.

- [X] A01 Confirm 041, 042 and 044 are merged: `includes/Services/class-operations.php`, `class-access.php`, `class-repair-operations.php`, `includes/Abilities/class-registrar.php`, `includes/CLI/class-commands.php`, `tests/helpers/abilities-api-doubles.php`, `docs/reference/agent-operations/core.json` and `repair.json` exist. If one is missing, stop. — no file
- [X] A02 Read the merged public API and note every difference from spec.md "Assumptions" (`Operations::run()`, the `Access` named constructors, `Registrar::ability_args()` / `is_registrable()` / `register_category()` / `register_abilities()`, the flag key, `Commands::command_map()` / `execute()` / `encode()`, the snapshot layout). Update `specs/048-agent-readiness-release/plan.md` where a name differs; the FRs do not change. Run `composer run test` on the base and keep the result. — `specs/048-agent-readiness-release/plan.md`
- [X] A03 [US1] Create the test file: class skeleton, `ROOT`, `setUp()` seeding (capability toggle on; options and `$wpdb` double as 040's contract tests seed them; secret and PII markers; 120 stored conversions, three with the hostile `utm_source` values of plan.md), private helpers `snapshots()`, `vectors( array $operation )`, `same_second( callable )`, `operation_vector_provider()` (fails if any operation yields zero vectors). (FR-001, FR-005) — `tests/unit/AgentSurfaceParityTest.php`
- [X] A04 [US1] `test_effective_catalog_equals_snapshot_union` and `test_every_operation_has_both_surfaces_and_is_readonly` (includes the recursive walk for `minimum` / `maximum` / `pattern` / `additionalProperties`). (FR-002, FR-004, FR-007, SEC-005, SEC-007) — same file
- [X] A05 [US1] `test_ability_matches_service` over the provider, using the clock bracket and `assertSame` on the whole envelope; no field removed; `WP_Error` results compared by code and `data.field`. (FR-002, FR-003, FR-006) — same file
- [X] A06 [US1] `test_cli_matches_service` and `test_surfaces_match_each_other`. (FR-002, FR-003, FR-006) — same file
- [X] A07 [US1] `test_list_conversions_clamp_contract`: `per_page: 5000` over the 120 rows gives exactly 100 rows and `input.clamped` on both surfaces. (FR-006, SEC-004) — same file
- [X] A08 [US1] `test_ability_args_are_read_only`. (FR-007) — same file
- [X] A09 [US1] `test_flag_on_registers_exactly_the_catalog`, `test_flag_off_registers_nothing` (flag `0`, and option absent) and `test_command_map_has_no_orphan`; the doubles are loaded inside the tests, per 041's loading rule. (FR-008, SEC-002) — same file
- [X] A10 [US1] `test_plan_repair_is_on_both_surfaces_and_read_only`. (spec US1 scenario 5) — same file
- [X] A11 [US1] `test_denied_ability_denied_user_command_and_operator`. (FR-009, SEC-001) — same file
- [X] A12 [US1] `test_no_marker_reaches_any_surface` and `test_untrusted_stored_values_are_inert`. (FR-010, SEC-003, SEC-006) — same file
- [X] A13 [US1] Sensitivity check in a scratch worktree, nothing committed: (a) drop one field in `Commands::encode()`, (b) register one extra ability name in `Registrar::register_abilities()`, (c) set `readonly` false on one `Core_Operations` entry, (d) force `meta.public` true in `ability_args()`, (e) set one operation's `cli` to `null`. Record which test failed for each in the PR description. If a mutation is not caught, add the missing assertion to the test file. (SC-001) — no committed file
- [X] A14 Verification: `composer run test` (whole suite, once more with `--order-by=random`: the new file does not change the outcome of 040's seam test or of 041's and 042's tests), `composer run phpcs`, `composer run phpstan`, `npm run quality:ratchet`. `git diff --stat` shows one new file. One `048a:` line under `= Unreleased =` in `changelog.txt` (040's prefix rule). — `changelog.txt`

**Checkpoint**: the parity gate is in place and green; any cross-slice fix is committed separately.

---

## 048b - Abilities toggle and flag lifecycle (User Story 3, Priority P1)

**Goal**: one default-off toggle in its own card, saved through the existing settings path; the flag is reset by a preserve-data uninstall.

**Independent Test**: `vendor/bin/phpunit tests/unit/AbilitiesExposureToggleTest.php tests/unit/UninstallAbilitiesFlagTest.php` and `node tools/qa/abilities-exposure-toggle.test.js`.

### Tests (write first; they must fail)

- [X] B01 Confirm 041 is merged and read the flag key in `includes/tracking/class-settings.php` (`'abilities_enabled' => 0` expected) and how `tests/unit/AdminSettingsPartialSaveTest.php` and `tests/unit/UninstallCompletenessTest.php` reach their subjects. — no file
- [X] B02 [P] [US3] Create `tests/unit/AbilitiesExposureToggleTest.php` with the cases of plan.md "Admin toggle / Tests". Fails before B05: the key is absent from the unified settings and a sent value is ignored. (FR-020, FR-021, FR-023, FR-024, SEC-001) — `tests/unit/AbilitiesExposureToggleTest.php`
- [X] B03 [P] [US3] Create `tests/unit/UninstallAbilitiesFlagTest.php`: preserve + flag `1` → option kept, flag `0`, all other keys equal; preserve + flag absent → the option is not written; full uninstall → option deleted; `Installer::UNINSTALL_OPTION_NAMES` contains `clicutcl_tracking_v2`. The first case fails before B07. (FR-043, SEC-002) — `tests/unit/UninstallAbilitiesFlagTest.php`
- [X] B04 [P] [US3] Create `tools/qa/abilities-exposure-toggle.test.js` per plan.md (own card `delivery-agents`, not collapsible, not inside `delivery-advanced`, label, no "MCP" / "AI client", link and `rel`, both PHP mappings, default, `uninstall.php`) and add it to the `test:admin` script. Fails before B05 to B07. (FR-022, FR-023, FR-025) — `tools/qa/abilities-exposure-toggle.test.js`, `package.json`

### Implementation

- [X] B05 [US3] `includes/admin/class-admin.php`: the `delivery.agents` read mapping in `get_unified_admin_settings()`, the `$delivery_agents` group and the `feature_flags` `sent_fields()` line in `save_unified_admin_settings()`, and `environment.abilities_api` in `get_settings_app_config()`. B02 green. (FR-020, FR-021, FR-023) — `includes/admin/class-admin.php`
- [X] B06 [US3] `assets/js/admin-settings-app.js`: the `delivery-agents` card before `delivery-advanced`, with the toggle, the note paragraph and the link, strings exactly as in plan.md; disabled with the WordPress 6.9 text when `config.environment.abilities_api` is false. The `delivery-advanced` card is not changed. (FR-022, FR-023, FR-025, SEC-008) — `assets/js/admin-settings-app.js`
- [X] B07 [US3] `uninstall.php`: the flag reset in the preserve-data branch, as in plan.md "Uninstall"; no write when the flag is absent or `0`. B03 and B04 green. (FR-043) — `uninstall.php`
- [X] B08 [US3] Run `tests/unit/AdminSettingsPartialSaveTest.php`, `tests/unit/UninstallCompletenessTest.php` and 040's conflict-scan settings parity test unedited: all green. If 044 is merged, run its tests too: the new `sectionId` must not break a test that enumerates cards. (BC-004, BC-007) — no file

### Docs (same change as the code)

- [X] B09 [P] [US3] `docs/guides/SETTINGS-AND-ADMIN.md` (Delivery tab: the card and toggle, option path `clicutcl_tracking_v2.feature_flags.abilities_enabled`, default 0, WordPress 6.9 requirement, uninstall reset; replace 041's "no UI yet"); `docs/reference/REST-API.md` (041's section: where the flag is set); `docs/guides/SECURITY-PRIVACY.md` (one paragraph on the flag's lifecycle: kept on deactivation, deleted by a full uninstall, reset by a preserve-data uninstall). (FR-034 in part, FR-033 in part) — the three files
- [X] B10 [US3] One `048b:` line under `= Unreleased =` in `changelog.txt`: the card, default off, the uninstall reset, the three tests. — `changelog.txt`
- [X] B11 Verification: `composer run test`, `composer run phpcs`, `composer run phpcompat`, `composer run phpstan`, `npm run test:admin`, `npm run smoke`, `npm run quality:ratchet`. List the seven new translatable strings in the PR (catalogs are refreshed in 048d). — no file

**Checkpoint**: the flag has one writer that can turn it on, one that can only turn it off, and a visible, default-off control with its consequences stated.

---

## 048c - Real-site evidence (User Stories 2, 5 and 7)

**Goal**: the two harness checks, their CI jobs, and the EVIDENCE file written from actual runs.

**Independent Test**: `tools/qa/e2e/agent-surfaces.sh` and `tools/qa/e2e/upgrade-from-1x.sh` exit 0; breaking one expectation in a scratch copy makes each exit 1.

### Agent surfaces: scripts

- [ ] C01 Confirm 041, 042 and 044 are merged and run the existing `tools/qa/e2e/ci.sh` once if podman is available; keep the result as the base. — no file
- [X] C02 [P] [US2] Create `tools/qa/e2e/mu/ct-e2e-doing-it-wrong.php`: inert unless option `ct_e2e_log_doing_it_wrong` is truthy; then appends `{ function, message, version }` per `doing_it_wrong_run` call to `wp-content/ct-doing-it-wrong.jsonl`. (FR-015) — `tools/qa/e2e/mu/ct-e2e-doing-it-wrong.php`
- [X] C03 [P] [US2] Create `tools/qa/e2e/agent-surfaces-seed.php`: 120 fixture conversions through the plugin's own store, fixture values only. (FR-012) — `tools/qa/e2e/agent-surfaces-seed.php`
- [X] C04 [P] [US2] Create `tools/qa/e2e/agent-surfaces-probe.php` producing the JSON of plan.md "Probe output contract"; every Abilities call behind `function_exists()`; `wp_get_abilities()` called with no argument; the run route discovered from `rest_get_server()->get_routes( 'wp-abilities/v1' )`; administrator, subscriber and no-user observations; the `per_page: 5000` call; prints no option value and no user data. (FR-014, FR-016) — `tools/qa/e2e/agent-surfaces-probe.php`
- [X] C05 [P] [US2] Create `tools/qa/e2e/verify_agent_surfaces.py` implementing assertions 1 to 13 of plan.md "Verifier assertions" and writing `agent-surfaces-summary.json`; reads expected names from `docs/reference/agent-operations/*.json` and the plugin version from `clicutcl.php`; no network access. (FR-013, FR-014, FR-015, FR-016, SEC-003, SEC-004) — `tools/qa/e2e/verify_agent_surfaces.py`
- [X] C06 [US2] Create `tools/qa/e2e/agent-surfaces.sh` per plan.md "Driver sequence": own pod, teardown trap, seed and subscriber, STDOUT / STDERR / exit captured per command without aborting on exit 1 or 2, three probe runs (flag off, on, off), `wp help ability` and plugin list recorded, verifier last. Executable bit set. (FR-011, FR-012) — `tools/qa/e2e/agent-surfaces.sh`
- [ ] C07 [US5] `tools/qa/e2e/setup.sh`: introduce `CT_E2E_WP_IMAGE` with the current image as default; no other change. Run `tools/qa/e2e/ci.sh` once to confirm it still passes. (BC-006) — `tools/qa/e2e/setup.sh`

### Upgrade from 1.x: scripts

- [X] C08 [P] [US7] Create `tools/qa/e2e/verify_upgrade.py` implementing assertions 1 to 10 of plan.md "Upgrade from 1.x" and writing `upgrade-summary.json`; reads the expected schema version from `includes/database/class-installer.php`; prints option differences by name and key path, never by value. (FR-040, SEC-003) — `tools/qa/e2e/verify_upgrade.py`
- [X] C09 [US7] Create `tools/qa/e2e/upgrade-from-1x.sh` per plan.md: pod without the plugin mount, baseline from WordPress.org (`CT_E2E_UPGRADE_FROM`) or `CT_E2E_UPGRADE_ZIP`, fixture settings, journey 1, snapshots, swap by restarting the web container with the checkout mounted, no `wp` command before the front-end and admin page loads, snapshots again, journey 2, Conversions screen, log, verifier. Executable bit set. If `run.py` does not hold on the baseline, add a reduced journey file next to it and say so in the README. (FR-040) — `tools/qa/e2e/upgrade-from-1x.sh` (and a reduced journey file only if needed)

### CI and README

- [X] C10 [US2] `.github/workflows/e2e-attribution.yml`: add jobs `agent-surfaces` and `upgrade-from-1x` as in plan.md "CI" (same pinned checkout SHA as the existing job, `permissions: contents: read`, `persist-credentials: false`, no secret, no new action, no `continue-on-error`; the upgrade job repeats the existing Playwright install lines). Existing job untouched. (FR-018, SEC-009) — `.github/workflows/e2e-attribution.yml`
- [X] C11 [P] [US2] `tools/qa/e2e/README.md`: sections "Agent surfaces" and "Upgrade from 1.x" (command, environment variables, what is asserted, outputs, that the harness installs no MCP adapter and does not call `wp ability run`, that the upgrade check downloads the baseline from WordPress.org). — `tools/qa/e2e/README.md`

### The runs and their evidence

- [ ] C12 [US2] Run `CT_E2E_OUT=<dir> tools/qa/e2e/agent-surfaces.sh` on the branch. If podman or the registry is not reachable in the working session, push and use the CI job's log as the run; say which in the evidence. Any failure: classify (harness bug, or defect in 040 to 044 code such as output-schema rejection, a core rejection of `per_page: 5000`, or a `_doing_it_wrong` notice), fix per the quality gates, re-run. (SC-002) — no file
- [ ] C13 [US2] Scratch check, not committed: change one expected schema id in a copy of a snapshot, one expected exit code in the verifier, and the expected clamp row count; confirm the script exits 1 each time. Record in the PR. — no committed file
- [ ] C14 [US5] Run the same script with `CT_E2E_WP_IMAGE` set to a WordPress 6.5 to 6.8 image that can be pulled (record the tag and the version `wp core version` printed). If none can be pulled, do not write the section as if it ran. (BC-002) — no file
- [ ] C15 [US2] If `ability-help.exit` is 0: read what `wp help ability` printed and make one attempt to run `clicktrail/get-status` with the syntax that help shows, flag on; keep the output. If it is non-zero, there is nothing to attempt. — no file
- [ ] C16 [US7] Run `tools/qa/e2e/upgrade-from-1x.sh` with the default baseline. Find out which version WordPress.org serves (`wp plugin install` output in the run) and, if the default was not available, re-run with the version that is. Any failed assertion: classify (harness, or a real upgrade defect owned by the slice that wrote the code), fix per the quality gates, re-run. A failed "old rows are listed" or a changed setting value is a release blocker, not a harness detail. (SC-002, FR-040) — no file
- [ ] C17 [US7] Scratch check, not committed: in a copy, make the verifier expect one more schema version and remove one name from the option allow-list; confirm exit 1 each time. Record in the PR. — no committed file
- [ ] C18 [US2] Write `tools/qa/e2e/EVIDENCE-<YYYY-MM-DD>-agent-surfaces.md` from the outputs of C12, C14, C15 and C16, in the layout of `tools/qa/e2e/EVIDENCE-2026-12-11-conversions.md`: what ran and how to reproduce; environment table (WordPress, WP-CLI, PHP, database, plugin commit); command table with exit codes; ability list with annotations (flag on) and its absence (flag off); REST as administrator, subscriber and anonymous; the clamp result; `_doing_it_wrong` result; `wp ability` (available or not, and C15's result); MCP (not installed by the harness; candidate class names checked; not tested); pre-6.9 section (ran with version X, or not run and why); "Upgrade from 1.x" (FR-041: baseline and zip source, schema before and after, row counts, option differences by name, Conversions screen, not covered); "Not verified" list (other WordPress and WP-CLI versions, multisite, any MCP adapter or other Abilities API consumer, a browser click on the toggle, large tables, other baselines). Only fixture hostnames and no secret; no option value. If C12 or C16 did not produce a passing run, this file is not written and 048d does not start. (FR-017, FR-041, SC-003, SEC-003) — `tools/qa/e2e/EVIDENCE-<YYYY-MM-DD>-agent-surfaces.md`
- [X] C19 One `048c:` line under `= Unreleased =` in `changelog.txt` naming the two checks and the EVIDENCE file. — `changelog.txt`
- [ ] C20 Verification: both new CI jobs green on the PR; the existing `e2e` job still green; `npm run quality:ratchet` (it counts CI steps) reports no removal; `git diff --stat -- includes/ assets/ clicutcl.php uninstall.php` is empty. — no file

**Checkpoint**: the release copy now has a source.

---

## 048d - Release 2.0.0 (User Stories 4 and 6)

Starts only after 048a, 048b, 048c and 043 are merged and C18's file exists.

### Setup

- [X] D01 Determine and state in the PR: (a) the path of spec FR-029: path A if `changelog.txt` has a `= 1.17.0 =` heading and `= Unreleased =` holds only slice-prefixed lines, else path B; (b) which of 045, 046, 047 are merged (FR-045). Collect the hand-over lists from the PR descriptions of 041 to 047 (layout lines, index links, security sentences, matrix rows, new strings, 043's Site Health wording, 045's notice wording) into this PR's description as a checklist. — no file
- [X] D02 Run on the base and record: `composer run test`, `phpstan`, `phpcs`, `phpcompat`, `npm run smoke`, `test:consent`, `test:attribution`, `test:admin`, `test:quality`, `quality:ratchet`, and the gates of 046 / 047 if merged. Later failures are attributed against this record. — no file
- [ ] D03 Compare the card strings of 048b (`HELP_ON`, `NOTE`) with the EVIDENCE file: who can list (subscriber list result), who can run (subscriber run status, permission results). If a sentence does not match what was observed, change the string in `assets/js/admin-settings-app.js` and the contract test's expectation with it, and say so in the PR. (FR-025) — `assets/js/admin-settings-app.js`, `tools/qa/abilities-exposure-toggle.test.js` only if a string changes

### Tests (write first; they must fail)

- [X] D04 [US4] Create `tests/unit/ReleaseMetadataTest.php` with the six tests of plan.md. On the base, `test_wp_cli_faq_lists_the_catalog_commands` fails (no FAQ entry); the others pass until D07. No current-version literal anywhere in the file. (FR-044, SC-005) — `tests/unit/ReleaseMetadataTest.php`
- [X] D05 [US6] Only if 046 is merged: `tests/unit/AgentSkillsContractTest.php` gains `test_version_range_lower_bound_is_not_above_the_plugin_version` (parses the lower bound of each skill's `clicktrail-version`, compares with the `CLICUTCL_VERSION` literal read from `clicutcl.php` using `version_compare`). Fails now; green at D07. No other line of the file changes. (FR-027) — `tests/unit/AgentSkillsContractTest.php`

### Skills (only if 046 is merged)

- [X] D06 [P] [US6] Re-read each of the nine `skills/clicktrail-*/SKILL.md` and `skills/README.md` against the merged snapshots, `docs/reference/WP-CLI.md`, `docs/reference/ABILITIES.md` and the evidence: fix ability names, CLI paths, flags (`--fail-on` included) and exit codes that differ; remove the "not yet available" marker from names a snapshot lists under `operations`; keep it on `run-test` and `apply-repair`; add to `skills/README.md` the checked-against version and the EVIDENCE link. State in the PR that this text changed because the requirement changed. (FR-026, FR-028) — `skills/README.md`, `skills/clicktrail-*/SKILL.md`

### Version, changelog, readme

- [X] D07 [US4] `clicutcl.php`: header `Version` and `CLICUTCL_VERSION` to `2.0.0`. `test_version_strings_agree` and `test_2_0_0_entry` are now red; D05's test is green. (FR-029) — `clicutcl.php`
- [X] D08 [US4] `changelog.txt`: rename `= Unreleased =` to `= 2.0.0 =`; first line per FR-029 and D01; rewrite the slice-prefixed lines into grouped release copy with no fact dropped (Site Health as a `Changed:` entry naming the newly listed tests, the count change and the three cache layers); on path B keep every other line and put the lifecycle line first. Wording within plan.md "Copy rules". (FR-030, FR-037) — `changelog.txt`
- [X] D09 [US4] `readme.txt`: `= 2.0.0 =` under `== Changelog ==` (first sentence per D01; one line per user-visible change, the Site Health line included) and under `== Upgrade Notice ==` (the path A or path B text of plan.md, adjusted for whether the release changes a table; count the characters: at most 300); the FAQ entry "Can I check ClickTrail from WP-CLI?" written from the merged snapshots. Leave `Stable tag` as it is unless the maintainer has answered plan open question 1 with "WordPress.org candidate". D04 green. (FR-031, FR-042) — `readme.txt`

### Registry and matrix

- [X] D10 [P] [US4] Read `includes/support/class-feature-registry.php` and its callers for how `features` entries are enumerated and which `runtime_surface` / `support_level` / `enablement_path` values are accepted; then add `agent_operations_cli`, `agent_operations_abilities`, `agent_repair_plans` to `config/feature-registry.json` with values those readers accept. Existing entries unchanged. (FR-035, BC-005) — `config/feature-registry.json`
- [X] D11 [US4] Add the four smoke ids to `config/feature-test-matrix.json` with evidence patterns that exist in the merged files, and the "Agent surfaces" group to `docs/guides/FEATURE-TEST-MATRIX.md` (automated: parity gate, toggle and uninstall tests, the two E2E checks; manual: a browser click on the toggle, any MCP client). `npm run smoke` green. (FR-035) — `config/feature-test-matrix.json`, `docs/guides/FEATURE-TEST-MATRIX.md`

### Docs (AGENTS.md docs-update matrix)

- [X] D12 [P] [US4] `docs/guides/SETTINGS-AND-ADMIN.md`: final pass over the subsections 041, 043, 044 and 048b added (one flag list, no "no UI yet" left); 044's line that card ids (`sectionId`) and control labels are referenced by repair plans. (FR-034) — `docs/guides/SETTINGS-AND-ADMIN.md`
- [X] D13 [P] [US4] `docs/reference/REST-API.md` (041's "Core Abilities API routes" section: observed list and run behaviour for administrator, subscriber and anonymous, with the evidence date); `docs/reference/ABILITIES.md` and `docs/reference/WP-CLI.md`: replace the "unit doubles only" lines with "last verified" pointing at the EVIDENCE file; state the clamp result as a tested fact and the `wp ability` observation exactly as the evidence states it. (FR-034) — the three files
- [X] D14 [P] [US4] `docs/guides/SECURITY-PRIVACY.md`: section "Agent and automation access" with every point of FR-033, including the data-leaves-the-site sentence, the two personal-adjacent operations and the `include_order_id` advice, built around 048b's lifecycle paragraph. (FR-033, SEC-010) — `docs/guides/SECURITY-PRIVACY.md`
- [X] D15 [P] [US4] `docs/guides/OPERATIONS-RUNBOOK.md`: pointer to `wp clicktrail doctor`, exit code 2 and `--fail-on`; final pass over 043's and 045's subsections. (FR-034) — `docs/guides/OPERATIONS-RUNBOOK.md`
- [X] D16 [P] [US4] `docs/architecture/CODE-MAP.md` (entries of FR-032 not already added by 040), `docs/architecture/PLUGIN-OVERVIEW.md` (boot seam, three surfaces, feature detection, the flag), `docs/README.md` (index lines for each reference doc that exists), `AGENTS.md` repository map (`skills/`, `tools/qa/playground/`, each if it exists). Confirm by reading that `docs/reference/HOOKS-REFERENCE.md` has 043's `debug_information` line; do not edit it. (FR-032, FR-039) — `docs/architecture/CODE-MAP.md`, `docs/architecture/PLUGIN-OVERVIEW.md`, `docs/README.md`, `AGENTS.md`
- [X] D17 [US4] Product copy: `README.en.md` and `README.pt-BR.md`, one section each on the agent surfaces, same content in both languages; `README.md`, two or three sentences and a link. Only the claims of plan.md "Copy rules" with their source; no claim about a slice that did not ship (FR-045); MCP adapters and `wp ability run` are named only with "not tested". If 046 shipped, keep its "Agent skills" paragraph and check it against the evidence. `test_product_copy_has_no_forbidden_phrase` green. (FR-036, FR-037) — `README.md`, `README.en.md`, `README.pt-BR.md`
- [X] D18 [US4] Trace each claim in `readme.txt`, the three readmes and the 2.0.0 changelog block to a test name or an evidence line, and list the mapping in the PR. (SC-003, SC-008) — no file

### Translations

- [ ] D19 [US4] Refresh the catalogs per `docs/guides/TRANSLATIONS.md`: regenerate `languages/click-trail-handler.pot`; `msgmerge` into `de_DE` and `pt_BR`; translate the new strings; `msgfmt --check`; `wp i18n make-json`. No fuzzy entry shipped. If the tools are not available in the session, leave the task open, do not hand-edit the catalogs, and say so in the PR with the list of new strings. (FR-038) — `languages/*`

### Verification

- [X] D20 `composer run test` (whole suite green, none skipped; `git diff --stat -- tests/` shows `ReleaseMetadataTest.php` and, if 046 shipped, the one-assertion change), `composer run phpcs`, `phpcompat`, `phpstan` (baseline and config unchanged), `npm run smoke`, `test:consent`, `test:attribution`, `test:admin`, `test:quality`, `quality:ratchet`, and the gates of 046 / 047 if merged. (SC-006)
- [X] D21 `npm run make-zip` and list the archive: contains `includes/Services/`, `includes/Abilities/`, `includes/CLI/`, `config/feature-registry.json`; does not contain `skills/`, `tools/`, `specs/`, `docs/`, `tests/`, `config/feature-test-matrix.json`. (SC-007)
- [ ] D22 Re-run `tools/qa/e2e/agent-surfaces.sh` and `tools/qa/e2e/upgrade-from-1x.sh` (or their CI jobs) on the final commit: `status.data` now reports `2.0.0`. Run the upgrade check from each baseline FR-041 requires (the version WordPress.org serves; the newest GitHub release if different). If anything in the outputs differs from the evidence file, update the file from these runs and its date. Existing `e2e` job still green. (SC-002, SC-003)
- [X] D23 Update the **Status** line of `specs/048-agent-readiness-release/spec.md` to what was done and how it was verified (which checks ran where, the evidence file name, the path of FR-029, which soft dependencies shipped, what was not run), and list in the PR: cross-slice fixes made, the answers to plan open questions, untranslated strings if any, and what remains unverified. Then the hand-off, not done by this slice: `RELEASING.md` steps 3 to 6 are the maintainer's (zip into `dist/releases/2.0.0/`; `dist/releases/2.0.0/CHANGELOG.md` copied from the `= 2.0.0 =` block of `changelog.txt`, then `vendor/bin/phpunit tests/unit/ReleaseMetadataTest.php` once more, which applies the FR-037 phrase check to that file; the skills archive as second asset if 046 shipped; tag, GitHub release, staging window), and so is the WordPress.org push.

---

## Dependencies & Execution Order

- External, hard: 041 before 048b; 041, 042 and 044 before 048a and 048c; 043 and 048a to 048c before 048d.
- External, soft: 045, 046 and 047 are not waited for. D01 records which of them are merged; D05, D06 and the conditional parts of D08, D09, D16, D17 and D19 apply only to those. If one merges after 048d, it carries its own release copy into the next version.
- 048a: A01 → A02 → A03 → A04 to A12 in order (one file) → A13 → A14.
- 048b: B01 → B02 to B04 in parallel → B05 → B06 → B07 → B08 → B09, B10 → B11.
- 048c: C01 → C02 to C05 and C08 in parallel → C06, C07, C09 → C10, C11 → C12 to C17 → C18 → C19, C20.
- 048d: D01 → D02 → D03 → D04, D05 → D06 → D07 → D08 → D09 → D10 → D11 → D12 to D16 in parallel → D17 → D18 → D19 last among the edits (every string final, D03's included) → D20 to D23.
- Nothing depends on this slice except the release cut.

## Notes

- Old task ids cited elsewhere: 043 cites this file's former T047 (`HOOKS-REFERENCE.md`), which no longer exists because 043 makes that edit itself; the former T061 (hand-off) is the second half of D23; the former T037 / T038 (Playground `abilities.json` / `cli.json`) are deleted with FR-019.
- Docs-update matrix (`AGENTS.md`) coverage: admin/settings B09, D12, D17; API/auth B09, D13; security B09, D14; operations D15; architecture and layout D16; runtime evidence C18; feature matrix D11; changelog A14, B10, C19, D08. Storage docs (`DATA-MODEL.md`) are 045's and are not edited here.
- The gates (048a to 048c) can merge without the version bump and are useful on their own. 048d is the release.
- Files beyond the release plan's touched list are named in plan.md "Structure Decision" and must be listed in the PR description of the PR that adds them.
- Commit after each phase; cross-slice fixes in their own commits.

## Implementation notes

Recorded on 2026-12-11 while implementing on branch `claude/nice-lamport-gljzqh`. Where this file or plan.md differed from the code, the code was followed.

### Environment limits

- No container runtime (no podman; a docker CLI without a daemon), no `msgfmt`, no `wp` (WP-CLI) and no `composer install`. Gates ran with local PHAR copies of PHPUnit, PHPCS (WPCS), PHPStan and the repository's `tools/qa/quality-ratchet.js`. `composer run phpcompat` could not run (PHPCompatibilityWP not installed).
- Not done for that reason, left open: C01, C07's `ci.sh` run (the `CT_E2E_WP_IMAGE` change itself is made), C12 to C18, C20 (CI jobs not run; no PR), D03 (no EVIDENCE file to compare the card strings with), D19, D22. There is no `tools/qa/e2e/EVIDENCE-*-agent-surfaces.md`; no doc claims runtime behaviour. ABILITIES.md, WP-CLI.md and REST-API.md say "unit doubles only" and that the e2e scripts exist but have not run, instead of pointing at an EVIDENCE file (FR-034 cannot be met without the run).
- C13 / C17 (verifier sensitivity) were checked on synthetic output directories in a scratch location instead of a real run: the passing set passes and each mutated set exits 1.

### 048a

- `tests/unit/AgentSurfaceParityTest.php` already existed (from 040 to 044 integration) with `test_snapshot_operations_are_the_catalog_and_on_both_surfaces`, `test_ability_cli_and_service_return_the_same_envelope` (covers A05 and A06: ability, CLI and service compared with `assertSame` on the whole envelope) and `test_invalid_input_is_refused_on_every_surface`. It was extended, not created; A03's skeleton is the existing one.
- A11: the WP-CLI doubles define `WP_CLI`, so a case with `WP_CLI` undefined cannot be built in the same process. The denied command case uses a non-administrator user id (like `--user`): `Commands::execute()` returns `clicktrail_forbidden`; with no user it runs as operator.
- A13 mutations (drop an envelope field in `Commands::encode()`, an extra ability, `readonly` false, `meta.public` true, a null CLI path) were each caught and reverted; nothing committed.

### 048b

- `tests/unit/AdminSettingsPartialSaveTest.php` carried 041's exception that `abilities_enabled` survives a full save; with the toggle the full payload now sends `delivery.agents.abilities_enabled`, so that exception was removed and the payload gained the field. The requirement changed (FR-020/FR-021); stated in commit `cb1a6a7`.
- `AbilitiesExposureToggleTest` checks the stored option after a save, not the settings echoed in the AJAX response, because `Option_Cache` keeps the pre-save value within one test request.
- B10 and C19: no `048b:` / `048c:` lines were added under `= Unreleased =`; this branch cuts 2.0.0 in the same change, so their content is folded into the `= 2.0.0 =` block directly.

### 048c

- Extra file not in plan.md: `tools/qa/e2e/upgrade-snapshot.php` (the before/after snapshot the upgrade verifier compares), so that the shell driver holds no inline PHP.
- `tools/qa/e2e/mu/ct-e2e-doing-it-wrong.php` has no `phpcs:ignore`.

### 048d

- D01: path B of FR-029 (no `= 1.17.0 =` heading; 1.17.0 was never cut). 045, 046 and 047 are merged in this tree (`includes/tracking/class-interaction-classifier.php`, `skills/`, `tools/qa/playground/` exist). The 2.0.0 block starts with a "Released: 2026-12-11." line and then the `lifecycle_disabled` behaviour change; `ReleaseMetadataTest` takes the first `*` line as the first entry.
- D02: on the base, `test_version_strings_agree` (once written) already failed because `readme.txt` had no `= 1.16.0 =` changelog entry while `Stable tag` said 1.16.0; plan.md expected it to pass until D07.
- D04: `ReleaseMetadataTest` has seven tests: plan.md's six plus `test_short_description_fits` (WordPress.org 150-character limit).
- D09: `Stable tag` set to `2.0.0` (instruction for this run). Besides the WP-CLI FAQ entry, a second FAQ entry "Can scripts or agents read ClickTrail remotely?" was added.
- D10: `support_level` for the three new features is `source_present_runtime_unverified`, not `shipped`, because nothing ran on a real site; the CLI and repair-plan features have `enablement_path` `none` (the value the registry uses), not an empty string; the abilities feature has `delivery.agents.abilities_enabled`.
- D17: README.en.md "current release is 1.15.0" and its pt-BR twin were left as they are: whether 2.0.0 goes to WordPress.org is the maintainer's decision (spec "Assumptions"). The pt-BR section names the card label in English because the string is not translated yet.
- D19 open: catalogs not refreshed (no gettext tools). Untranslated strings (7, `assets/js/admin-settings-app.js`): "Automation & agent access"; "Read-only access to ClickTrail diagnostics and attribution data for scripts and agents. WP-CLI needs no setting; the switch below adds remote access."; "Allow remote read-only access through the WordPress Abilities API"; the HELP_ON text ("Off by default. When on, …"); "Requires WordPress 6.9 or later. WP-CLI commands (wp clicktrail …) work on this site."; the NOTE text ("Before you turn this on: …"); "What this opens, in detail (ABILITIES.md on GitHub)".
- D21: `npm run make-zip` lists `includes/Services/`, `includes/Abilities/`, `includes/CLI/` and `config/feature-registry.json`, and no `skills/`, `tools/`, `specs/`, `docs/`, `tests/` or `config/feature-test-matrix.json`. In this worktree `vendor` is a symlink to a local dev vendor, which `.distignore`'s `vendor/` (a directory pattern) does not match, so that zip also held dev stubs; a normal checkout has a real `vendor/` directory or none. The zip was deleted.
- D18 mapping: "read-only `wp clicktrail` commands, JSON, exit codes 0/1/2" → `CliCommandsTest`, `AgentSurfaceParityTest`; "abilities registered only when turned on, off by default" → `test_flag_off_registers_nothing`, `test_flag_on_registers_exactly_the_catalog`, `AbilitiesExposureToggleTest`; "preserve-data uninstall turns it off" → `UninstallAbilitiesFlagTest`; "repair plans, nothing applied" → `test_plan_repair_is_on_both_surfaces_and_read_only` and 044's planner tests; "Site Health checks and Info section" → `SiteHealthServiceTestsTest`, `SiteHealthDebugInformationTest`; "data leaves the site; personal-adjacent" → APPLICATION-SERVICES.md classification table. No upgrade-preserves-data claim is made (no run).

### QA pass

- FR-024 / SEC-002 bug fixed: the settings backup import (`Restore Backup`, `clicutcl_import_settings_backup`) wrote `clicutcl_tracking_v2` from the file through `Tracking_Settings::sanitize()`, so a backup exported from a site with the abilities flag on (or edited by hand) turned remote access on: a second writer next to the card. The import now keeps the site's current value of the flag. Tests: `AbilitiesExposureToggleTest::test_backup_import_does_not_turn_the_flag_on`, `test_backup_import_keeps_the_current_flag`, and `test_only_known_code_names_the_flag` (every PHP file that names the flag is a known reader or writer). Docs: SECURITY-PRIVACY, SETTINGS-AND-ADMIN, changelog.
- FR-031: the 2.0.0 Upgrade Notice lacked "No setting changes." (plan.md path B wording); added (297 characters). `ReleaseMetadataTest::test_2_0_0_entry` now also asserts `schema 7`, the backup advice and `No setting changes`.
- FR-043 multisite: `UninstallAbilitiesFlagTest::test_preserved_data_resets_the_flag_on_every_site_of_a_network` (three sites, writes only where the flag was on).
- FR-006 / SEC-006: the clamp contract now compares the ability and CLI envelopes whole (same second), and the untrusted-values test compares all three surfaces, the ability's execute callback included.
- BC-004 / SC-004: `AdminSettingsPartialSaveTest` at `origin/main` fails against the 041 + 048b code (its fixture stores every flag as 1 and its main-branch payload sends no `agents`, so `abilities_enabled` stays 1). The 048b edit (payload sends the field) is the requirement change recorded in cb1a6a7; BC-004's "passes unedited" cannot hold.
- SC-001 scratch mutations re-run (not committed): field dropped in `Commands::encode()` 12 failures; ability under a name not in the catalog 5; `readonly` false on `get-status` 8; `meta.public` true 1; `doctor` CLI path null 7.
