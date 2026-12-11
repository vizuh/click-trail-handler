# Tasks: WordPress Playground blueprints and scenarios for a compatibility lab

**Input**: [spec.md](spec.md), [plan.md](plan.md)

**Tests**: required by the spec. Each test task names what fails on the base commit (`main` @ `5a77d42`, or the merge commit of 040 once it lands).

Format: `[ID] [P?] [Story] Description. — files`. `[P]` = different files, no dependency on an unfinished task.

## Quality gates (apply to every task)

- No new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, PHPStan baseline entry, `ignoreErrors` rule, `markTestSkipped` / `markTestIncomplete` or `continue-on-error`. `node tools/qa/quality-ratchet.js` must report no growth. The fixture mu-plugin carries no suppression comment even though `tools/` is outside `phpcs.xml.dist`.
- An unsupported lab case is a scenario entry with a reason, reported by the runner. It is never expressed as a skipped test and never deleted to make a run pass.
- No file under `includes/`, `assets/`, `clicutcl.php`, `uninstall.php`, `tests/bootstrap.php`, any existing test, `tools/qa/quality-ratchet.js`, `tools/qa/e2e/`, `.distignore`, `readme.txt`, `README*.md`, `docs/README.md`, `docs/architecture/*`, `docs/guides/FEATURE-TEST-MATRIX.md`, `config/feature-test-matrix.json`, `docs/reference/integration-capabilities.json` or `docs/reference/agent-operations/*.json` is edited.
- No SQL, no `$wpdb` write call, no `eval`, no hook registration in the fixture. No PHP, SQL or shell in a blueprint or scenario beyond the fixed entry line.
- No runtime claim is written (README, reference doc, EVIDENCE, changelog, spec Status) for a case without a result file from a real run. "Defined, not run" is an acceptable and expected state.
- Third-party versions are exact everywhere: WordPress, PHP minor, plugin zips, the Playground CLI.

## Phase 1: Setup

- [X] T001 Read, as merged by 040: `includes/Services/class-operations.php`, `class-access.php`, `class-result.php`, the nine services and `class-doctor-service.php` (every core operation has a scenario file), and `docs/reference/agent-operations/core.json`. Write down (PR description) every difference from `specs/040-application-services/plan.md` in: the `Operations::run()` and `Access::from_runtime()` signatures, operation ids and schema ids, finding and warning codes, `data` paths used in plan.md's scenario table; and, for the summary and the doctor, the three rules the new cases rest on: the group order (conversions descending, then source, medium, campaign ascending), the doctor's fixed section order, and one copy per code and context for a finding raised by two sections. Record whether 045 is on the base (`Installer::DB_VERSION`, `method_exists( Installer::class, 'touch_events_provenance_ready' )`); that decides the `db.version` pin and the support state of the `schema6-write-path` case in T008. Read `includes/server-side/class-settings.php`, `includes/Modules/consent-mode/class-consent-mode-settings.php` and `includes/settings/class-attribution-settings.php` for the stored option shapes the three option fixtures must write (plan assumption P4). If 040 is not merged, stop after T002 to T010 and T014 to T016 (everything that needs no service), and say so in the PR. — no file
- [X] T002 Create the directory skeleton with a `.gitkeep`-free layout (files arrive in later tasks): `tools/qa/playground/{blueprints,mu,scenarios}`. — `tools/qa/playground/`

## Phase 2: Foundational (blocks every story)

Tests first.

- [X] T003 [US2] Offline gate, sections 1 to 3 and 5 of plan.md: committed lab valid; catalog link; the seven in-memory negative cases (unknown operation, `wp: "latest"`, slug-only `installPlugin`, forbidden step `runSql`, foreign `runPHP` code, missing fixture, `unsupported` with empty reason), plus: reserved operation in a supported case, duplicate case id, blueprint used by no case, `__proto__` path segment, unknown key in a case, `expect.error` together with `expect.schema`, a `findings.count` code that is also in `findings.absent` with a count above 0, a `confined.text` shorter than 8 characters or containing `"`, a case id that does not start with its file id and a dot, a `readonly` core operation with no scenario file, an operation with no supported case on `wp-minimum`. **Fails on base: `tools/qa/playground/lab.js` and the lab files do not exist.** — `tools/qa/playground-lab.test.js`
- [X] T004 [US1] Gate section 4, `checkResult` cases with literal result objects: pass; required finding missing; forbidden finding present; excluded evidence basis present; data path missing; `equals` on `49.99` against `49.9900` given as number and as numeric string; `length`, `min`, `max`, `type`; marker found in raw text; `findings.count` met, exceeded and expected 0; a code of `warnings.absent` present; `confined` met, text also in a finding message, text also in an object key outside the subtree, text missing under the path; `lab.error` set → `env`; `lab.error` `storage_not_ready` → `fail`, detail carrying `db_version`, `db_expected_version` and `touch_events_ready` from the seed report; unparsable text → `env`; expected error matched; expected error but an envelope came back; unexpected error. **Fails on base: module absent.** — `tools/qa/playground-lab.test.js`
- [X] T005 [US2] `lab.js`: `loadCatalog`, `loadLab`, `validateBlueprint`, `validateScenario`, `validateLab` with the rules of plan.md (Blueprints, Scenario file contract). Problems are strings of the form `<file>: <json path>: <what>`. Throws a clear error when `docs/reference/agent-operations/core.json` is missing. — `tools/qa/playground/lab.js`
- [X] T006 [US1] `lab.js`: `checkResult`, `renderEvidence` and the CLI verbs `validate`, `cases`, `case`, `check`, `evidence`. Own-property path walk; numeric comparison; raw-text marker search; `findings.count`; `confined` on the parsed value; `storage_not_ready` as `fail`; the evidence table with the schema columns and the "Schema:" header line; no `child_process`. — `tools/qa/playground/lab.js`

**Checkpoint**: T003 and T004 fail only on "no blueprint / scenario / fixture committed yet".

## Phase 3: User Story 2 - Blueprints, scenarios and the offline gate (P1)

- [X] T007 [P] [US2] Six blueprints with the shape and pins of plan.md. Entry line identical in all six. — `tools/qa/playground/blueprints/wp-minimum.json`, `wp-latest.json`, `woocommerce.json`, `forms-cf7.json`, `consent-plugin.json`, `optimizer.json`
- [X] T008 [P] [US2] [US4] [US5] Ten scenario files with the 38 cases of plan.md's scenario table, corrected by T001's differences (the PR lists each correction and its source in merged 040 code). The `db.version` pin of the two `status` cases is `Installer::DB_VERSION` as found in T001. Every case `supported`, with one exception: `conversions.wp-latest.schema6-write-path` is `unsupported` with reason "needs schema 7 (045), not merged" when T001 found 045 absent. — `tools/qa/playground/scenarios/status.json`, `integrations.json`, `tracking-health.json`, `attribution-summary.json`, `conversions.json`, `delivery-health.json`, `form-inspection.json`, `consent-check.json`, `compatibility.json`, `doctor.json`
- [X] T009 [US2] `test:playground` script. Run `npm run test:playground`: green once T011 has added the fixture list (until then only the "fixture exists" rule fails). — `package.json`
- [X] T010 [US2] Add the step "Validate the Playground lab (offline)" to the `ratchet` job after "Test the ratchet itself". No other line of the workflow changes; no install step; `permissions` unchanged. — `.github/workflows/quality-gates.yml`

## Phase 4: User Story 1 and 4 - Fixture mu-plugin (P1, P2)

Tests first.

- [X] T011 [US1] [US4] PHPUnit cases of plan.md: inert without `CT_LAB` (no output, no file, no option write recorded); `CT_LAB_FIXTURES` constant equals the list the gate's regular expression extracts from the file text; each fixture deterministic, at most 10 events, unique event keys except the declared replay, timestamps below `CT_LAB_NOW`, intakes within `Touch_Events_Store::INTAKES`; `build_row()` over `baseline` (null only for the consent-denied entry; intake, integration, `created_at` and `Conversions_Query::status_for()` per row as tabled; `session_id` and `visitor_id` carry the markers on row 1); `baseline` integration keys are `''`, `woocommerce`, `calendly` or a `Form_Integration_Manager::PLATFORM_KEYS` value; marker hygiene (no e-mail pattern, no 24+ character token, endpoint hosts end in `.invalid`); option keys equal the owning classes' public constants or, for `schema6-write-path`, `Installer::DB_VERSION_OPTION` and the literal marker name (looked up in `Installer::UNINSTALL_OPTION_NAMES` when 045 is on the base); `ct_lab_storage_ready()` over the four input combinations of plan.md; `ct_lab_fixture_available()`; every `db.version` pin in `scenarios/status.json` equals `Installer::DB_VERSION`; forbidden-token scan of the fixture source; every finding and warning code named in `scenarios/*.json` is a quoted literal under `includes/Services/`. **Fails on base: the fixture file and scenario files do not exist.** — `tests/unit/PlaygroundLabFixturesTest.php`
- [X] T012 [US1] [US5] Fixture: constants, `ct_lab_fixture_events()`, `ct_lab_fixture_options()`, `ct_lab_storage_ready()` (pure), `ct_lab_fixture_available()`, the six fixtures of plan.md including `schema6-write-path`, header "Lab only. Never deploy." — `tools/qa/playground/mu/ct-lab-fixtures.php`
- [X] T013 [US1] [US4] Fixture: `ct_lab_run()`, `ct_lab_read_case()`, `ct_lab_seed()`, `ct_lab_write()` in the order and with the error codes of plan.md, including the seed report fields `db_version`, `db_expected_version`, `touch_events_ready`, `storage_ready`, `provenance_ready` and the `storage_not_ready` stop before any `record()` call and before any operation (spec FR-012, FR-027). Reads only `id`, `operation`, `input`, `fixture`, `actor`; calls `Operations::run()` with `Access::from_runtime()` after `wp_set_current_user()`; one file write. T011 and `npm run test:playground` green. — `tools/qa/playground/mu/ct-lab-fixtures.php`

**Checkpoint**: PHPUnit and the offline gate are green with no network.

## Phase 5: User Story 1 - Runner (P1)

- [X] T014 [US1] Gate section 5, runner hygiene: default CLI version is exact and equals the one `loadLab` reports; no `eval`, no `latest`, no unquoted `$` expansion in the `npx` call (line-level check); mounts are exactly the three of plan.md. **Fails on base: `run.sh` absent.** — `tools/qa/playground-lab.test.js`
- [X] T015 [US1] [US3] Runner per plan.md steps 1 to 7: `set -euo pipefail`; validate first; one site per supported case; `PASS` / `FAIL` / `UNSUPPORTED` lines; `FAIL storage_not_ready (…)` counts as a failed case; exit 0, 1 or 2; `CT_LAB_OUT`, `CT_LAB_PLUGIN`, `CT_LAB_CLI_VERSION`; `--evidence <file>`; never writes inside the repository unless `--evidence` points there. Executable bit set. — `tools/qa/playground/run.sh`
- [X] T016 [US1] Dry check without Playground: point `lab.js check` at hand-written result files for one passing and one failing case and confirm the runner's line format and exit-code mapping (temporary files outside the repository; nothing committed).

## Phase 6: User Story 3 - Real runs and evidence (P1; needs network and merged 040)

If 045 is in the same release as this lab, T022 and T023 are run on a base that contains 045, whichever of the two slices merged first. When 047 merges first, T017 to T021 may run on the schema-6 base, T022 and T023 are then run again after 045 merges (in 045's pull request or in 048), and the earlier EVIDENCE file is replaced. If 045 moves to a later release, T022 and T023 run once on the schema-6 base.

- [ ] T017 [US3] Decide and record whether the working copy can be mounted as is. Run one case with the working copy (dev `vendor/` present) and once with a copy made without `vendor/`, `node_modules/`, `.git/`. Same `result.json` → mount as is. Different or failing → the runner mounts the filtered copy; update `run.sh` and note it for the README. — `tools/qa/playground/run.sh` (only if needed)
- [ ] T018 [US3] Resolve assumption P1: make one case fail inside PHP (temporary, uncommitted change) and record the CLI's exit code and output; adjust the runner's environment-failure detection if it relied on a non-zero exit that does not happen. — `tools/qa/playground/run.sh` (only if needed)
- [ ] T019 [US3] Resolve assumption P2: run once with the proxy variables pointing nowhere; confirm exit 2 and a message that names the failed download. — `tools/qa/playground/run.sh` (only if needed)
- [ ] T020 [P] [US3] Resolve assumption P3 and spec A5: boot each blueprint once. For a pin that does not boot on SQLite, try the nearest exact version; if none boots, mark that blueprint's cases `unsupported` with the observed error class in `unsupported_reason`. Try `"wp": "6.5.15"`-style patch pins; keep the minor form only where the patch form is refused. — `tools/qa/playground/blueprints/*.json`, `tools/qa/playground/scenarios/*.json`
- [ ] T021 [US3] Run `tools/qa/playground/run.sh` (all cases). For each `FAIL`: decide from merged 040 code whether the expectation or the service is wrong. Fix a wrong expectation and list it in the PR with the reason; report a service defect as an issue against 040 and leave the case failing or, if it cannot work on Playground at all, mark it `unsupported` with the reason. Do not weaken an expectation to obtain a pass.
- [ ] T022 [US3] Repeat the storage probe of spec.md from the committed lab, on the base described above. The seed report of `conversions.wp-minimum.baseline` and `conversions.wp-latest.baseline` must show `touch_events_ready` true, `storage_ready` true, `record_calls` 8, `rows_visible` 5, `db_error` empty, and `db_version` equal to `db_expected_version`: 7 with `provenance_ready` true when 045 is on the base, 6 with `provenance_ready` null when it is not. Three outcomes are recorded in the spec's "Storage on Playground's SQLite backend" section with date and versions, none is edited away: (a) as expected; (b) with 045, `db_version` 6, `db_expected_version` 7, `provenance_ready` false: the SQLite driver did not add the four columns; copy `db_error`, leave the two `status` cases failing, report it to 045 and say in the README that the lab runs on the schema-6 column set; (c) any case reporting `storage_not_ready`: storage did not come up on that blueprint; the "no case is unsupported for storage reasons" sentence is removed and the failing blueprints are named. Also record the stored campaign value of baseline row 6 (plan.md expects `=HYPERLINK("http://capture.invalid")`). With 045 on the base, run `conversions.wp-latest.schema6-write-path` and record its seed report (`db_version` 6, `db_expected_version` 7, `provenance_ready` false, `rows_visible` 5).
- [ ] T023 [US3] Run all cases twice into two output directories; `diff -r` of the `result.json` files must be empty (spec SC-003). Generate the evidence file from the second run with `--evidence`; its header carries the schema version from the seed reports. Commit it only if it came from this run and, when 045 is in the release, only from a base that contains 045 (an earlier schema-6 file is deleted in the same commit, not kept beside it). — `tools/qa/playground/EVIDENCE-<yyyy-mm-dd>.md`
- [X] T024 [US3] If T017 to T023 could not be run (no network, or 040 not merged): commit no EVIDENCE file, keep every case in the support state T008 gave it and unrun, and state in the README, the reference doc, the changelog line and the spec Status that the scenarios are defined and validated offline only.

## Phase 7: Documentation

- [X] T025 [P] [US3] README per spec FR-025: purpose and non-goals (not PHPUnit, not the podman harness, SQLite not MySQL); prerequisites (Node, network, no container); `run.sh` usage, environment variables and exit codes; matrix table with the pins as committed after T020; the ten scenario files against the ten core operations; fixtures, with the statement that `schema6-write-path` sets two options and issues no DDL, so it shows the column-optional write and read path on SQLite and not an upgrade of a 1.x table; the schema version the last recorded run used and the three storage states of spec.md "Schema 7"; scenario and result contracts in brief with a pointer to the reference doc; storage finding with date and versions and the `DECIMAL` difference; not covered (the list of plan.md); unsupported cases with reasons (or "none"); run status (EVIDENCE file name, or "not run"); how to add a case; warning that the mu-plugin is lab-only. — `tools/qa/playground/README.md`
- [X] T026 [P] Reference doc with the house header (audience, canonical for, update when, last verified against plugin version, runtime verification: what was run and when, or "offline validation only"): matrix; scenario file contract and result file contract (field tables of plan.md); how the lab relates to `docs/reference/agent-operations/*.json`; evidence meaning (a lab pass is not `staged_e2e` in `integration-capabilities.json` terms); SQLite storage finding; limits. Commands are not duplicated: link to the README. — `docs/reference/COMPATIBILITY-LAB.md`
- [X] T027 [P] Quality-posture trigger: one paragraph after the existing harness paragraph: what the lab checks, `npm run test:playground` (offline, in CI), `tools/qa/playground/run.sh` (manual, network), link to the reference doc. — `docs/guides/CODE-QUALITY.md`
- [X] T028 `changelog.txt`, under `= Unreleased =`, in the existing style, one line: "Tests: WordPress Playground compatibility lab under `tools/qa/playground/` (not shipped): six pinned blueprints (WordPress 6.5 without the Abilities API, 7.2, WooCommerce, Contact Form 7, Complianz, Autoptimize), a fixture that seeds fixed data through the plugin's own PHP API, and 38 scenario cases in ten files, one file per core operation (attribution summary, tracking health, form inspection and the doctor included), that call read-only operations and compare the result envelope. `npm run test:playground` validates blueprints and scenarios offline and runs in CI; booting the lab is a manual command and needs network access." followed by what was actually run (T023's file name and counts, or "Scenarios not run yet") and the test file names. — `changelog.txt`
- [X] T029 Docs not edited, confirm by diff: `docs/reference/REST-API.md`, `HOOKS-REFERENCE.md`, `INTEGRATIONS.md`, `integration-capabilities.json`, `agent-operations/*.json`, `docs/architecture/*`, `docs/guides/SECURITY-PRIVACY.md`, `OPERATIONS-RUNBOOK.md`, `SETTINGS-AND-ADMIN.md`, `FEATURE-TEST-MATRIX.md`, `docs/README.md`, `readme.txt`, `README*.md`, `AGENTS.md`, `docs/adr/*` (unless the maintainer answers plan Q1 with "ADR needed", in which case add `docs/adr/0002-…` and the Quality Gates line in `AGENTS.md` in this PR).

## Phase 8: Verification

- [X] T030 `npm run test:playground`, `npm run test:quality`, `node tools/qa/quality-ratchet.js --base <base>`: green, no growth. `composer run test`: green, new test file included. `composer run phpcs` and `composer run phpstan`: unchanged results (no file in their paths changed).
- [X] T031 Confirm on the base commit that `tests/unit/PlaygroundLabFixturesTest.php` and `tools/qa/playground-lab.test.js` fail (CI "New tests on base" for the PHPUnit file; by hand for the Node file).
- [X] T032 `npm run make-zip` and list the archive: no `tools/qa/playground` entry, no `ct-lab-fixtures.php`.
- [X] T033 `git diff --stat` against the base shows only: `tools/qa/playground/**`, `tools/qa/playground-lab.test.js`, `tests/unit/PlaygroundLabFixturesTest.php`, `docs/reference/COMPATIBILITY-LAB.md`, `docs/guides/CODE-QUALITY.md`, `changelog.txt`, `package.json`, `.github/workflows/quality-gates.yml`, `specs/047-playground-compatibility-lab/*`. Anything else is reverted or justified in the PR.
- [X] T034 Update the Status line of spec.md with what was actually run (offline gate and PHPUnit only, or the lab as well, with date and versions); carry plan.md's open questions Q1 to Q3 and Q5 and any unresolved assumption (P1 to P4, A4, A5, A7) into the PR description, with the schema version the recorded run used and the hand-over lines for 045 and 048 from spec.md "Review decisions".

## Dependencies

- External: 040 merged before T001 completes, T008's corrections, T013's two service calls, T011's literal-code case and all of Phase 6. 041, 042, 043 and 046 neither block nor are blocked. 045 does not block the lab files, the gate or T017 to T021; if it is in the same release it must be on the base for the committed run of T022 and T023, and the slice that merges second sets the `db.version` pin to 7 and switches `conversions.wp-latest.schema6-write-path` to `supported` (the PHPUnit pin check of T011 fails until the pin moves). 044 adds `repair.json`, which the gate reads when present; no case names `plan-repair` in this slice.
- T003, T004 → T005, T006 → T007, T008 → T009, T010.
- T011 → T012 → T013. T012 unblocks the gate's "fixture exists" rule (T009 green).
- T014 → T015 → T016.
- T013, T015 → T017 → T018, T019, T020 → T021 → T022 → T023. T024 replaces T017 to T023 when they cannot run.
- T020, T023 or T024 → T025, T026, T028 (they quote pins and run status).
- Everything → T030 to T034.

## Parallel opportunities

- T007 and T008 (different files) once T005 exists.
- Phase 4 (fixture, PHPUnit) and Phase 5 (runner) touch different files.
- T025, T026, T027 are independent of each other.

## Handoff to 045

- If 045 merges after this slice: `tools/qa/playground/scenarios/status.json` `db.version` 6 → 7; `conversions.wp-latest.schema6-write-path` → `supported` with an empty reason; re-run T022 and T023 and replace the EVIDENCE file.
- The lab's fixture calls `Touch_Events_Store::record()` with five arguments and reads `Installer::touch_events_provenance_ready()`, `Installer::TOUCH_EVENTS_MIN_DB_VERSION` and the marker option name; a rename there is a change here.

## Handoff to 048

- Ability and CLI scenarios: add a `surface` field to the scenario contract (bump `contract` to 2) or new fixture entry points; this slice's cases keep calling `Operations::run()`.
- `docs/README.md` index link to `docs/reference/COMPATIBILITY-LAB.md`; any `FEATURE-TEST-MATRIX.md` row; the `wp-latest` pin when `Tested up to` moves (plan Q2).
- A scheduled or on-demand CI job for the lab, only with a run that shows it working there (plan Q3).
- The lab's EVIDENCE file is cited for the release only if its "Schema:" header matches the release's `Installer::DB_VERSION`.
- `abilities.json` and `cli.json` can mirror the ten scenario files one to one; no operation lacks a name on either surface (040 open question 1, closed).

## Implementation notes

Written by the implementing engineer after the code. Where the code and this spec disagreed, the code was followed; each case is listed here.

### What was run, and what was not

- Run: `npm run test:playground` (offline gate, 63 checks), PHPUnit with the new `tests/unit/PlaygroundLabFixturesTest.php` (15 tests) and the full suite, phpcs, PHPStan and the quality ratchet, all green. T031: with `tools/qa/playground/` moved aside (the base state), the gate stops on the missing `lab.js` and all 15 PHPUnit tests error. T032: `npm run make-zip` lists no `tools/qa/playground` or `ct-lab` entry. T016: `run.sh` was run with a stub `npx` on `PATH` that wrote hand-made result files: `PASS`, `FAIL <detail>`, `FAIL storage_not_ready (db_version 6, expected 6, touch_events_ready false)` and `ENV` lines came out as specified, with exit 1 for failures only and exit 2 when an environment failure was present; `CT_LAB_OUT` inside the repository is refused before anything is created; `--evidence` rendered the table and the `Schema:` header.
- Not run: T017 to T023. The implementer had no network access to `playground.wordpress.net`, `downloads.wordpress.org` or the npm registry, so no case has booted, assumptions P1 to P3, A4 and A5 are unresolved, and no EVIDENCE file is committed (T024 applied: README, reference doc, changelog line and spec Status say so).
- T001 findings were to go in a PR description; there is no PR from this session, so they are here.

### T001: merged 040 against plan.md

- Unchanged from the plan: `Operations::run( string $id, array $input, Access $access, ?int $now )`, `Operations::get()`, `Access::from_runtime()` (operator mode only under WP-CLI with no user and not in cron, so the `runPHP` step always checks `manage_options`), the ten operation ids and schema ids of `core.json`, the doctor's section order (`Doctor_Service::SECTIONS`), one finding per code and context in the doctor (`Result::merge_findings()` keys on the finding identity), and the summary's group order (conversions descending, then source, medium, campaign ascending, case-folded).
- `forms.capture_disabled` does not exist: 040 unified it on `integrations.detected_capture_off` (040 tasks.md, "Finding codes changed"). The `form-inspection` cases assert `integrations.detected_capture_off` absent instead.
- 045 is not on the base (`Installer::DB_VERSION` is 6, no `touch_events_provenance_ready()`): the `status` cases pin `db.version` 6 and `conversions.wp-latest.schema6-write-path` is committed `unsupported` with "needs schema 7 (045), not merged". The gate has a check that fails once the method exists and the case is still unsupported.
- Stored option shapes (plan assumption P4): `clicutcl_server_side` is read by `Server_Side\Settings::get()` and `Dispatcher` as `enabled`, `endpoint_url`, `adapter`; `clicutcl_consent_mode` follows `Consent_Mode_Settings::get_default()` (the fixture writes all seven keys, `regions` empty); no fixture writes `Attribution_Settings::OPTION_NAME`, which stays in the allowed set only.

### Deviations and additions

- `consent-check.consent-plugin.default`: "`detected_cmps` min length 1" is not expressible (`min` compares numbers). The case asserts `detected_cmps.0.key` equals `complianz`: `Setup_Detector::detect_cmp()` lists Complianz before the WP Consent API.
- Expectations added beyond the plan's case table, each read from the merged 040 code: `db.expected_version` and `site.multisite` in `status`; `runtime_keys_unmatched` (`calendly` is not a candidate integration, so it is the one unmatched key on the `forms-cf7` baseline) and `detected_capture_off` absent in `integrations`; `window.days` 30, `other` null and `input.clamped` absent in the summary; `per_page` 20 and `storage.not_ready` absent in `conversions`; `last_error` null and `adapter` in `delivery-health`; `consent_mode.enabled` and `cmp_source` in `consent-check`; `php.minimum`, `wp_cli.runtime`, `caching.0` (`Autoptimize`) and `woocommerce.hpos` type in `compatibility`; `builders` length 0 in `form-inspection`. Statuses are narrowed where the code fixes them (`attention` when a medium or high finding is certain, `ok` where a service adds no finding).
- The anonymous denial also asserts `must_not_contain` `clicktrail/status.v1`, so an envelope next to the error fails the case.
- Fixture: besides the plan's functions it has `ct_lab_validate_case()` (pure, so PHPUnit can test the five-key whitelist), `ct_lab_event()`, `ct_lab_entry()`, `ct_lab_output()`, and constants `CT_LAB_DIR`, `CT_LAB_PROVENANCE_OPTION`, `CT_LAB_MARKER_ENDPOINT`. Each `record()` entry carries `replay_of` (index of the replayed entry or null), which is how the replay is declared. `ct_lab_fixture_options( 'schema6-write-path' )` reads `TOUCH_EVENTS_MIN_DB_VERSION` with `defined()`/`constant()`, so the file loads on a base without 045.
- `lab.seed` is present in every result that reached seeding, not only for `storage_not_ready` (the plan's own example result shows it on a passing case).
- `lab.js`: a `reason <id>` verb, so the runner prints the unsupported reason without reading scenario JSON in the shell; `evidence` takes `--commit`, `--dirty`, `--cli`, `--date` from `run.sh`, because `lab.js` uses no child process. Blueprint rules beyond the plan: `$schema` must be the Playground schema URL, `meta` holds only `title`, `installPlugin.options` is exactly `{ activate }`, and a `click-trail-handler` zip URL is rejected. Comparison details the plan left open: `must_not_contain` is searched in the raw text and in every parsed key and string; `type: float` accepts integers (JSON cannot tell `6.0` from `6`); `confined.under` must name an array or object (the rest of the file is walked with that subtree skipped by identity); `unsupported_reason` must be empty for a supported case and single-line.
- Runner: an environment failure prints `ENV <case> <detail>` (the spec names only the `PASS`, `FAIL`, `UNSUPPORTED` lines); a non-zero CLI exit is reported as `ENV` with the last five log lines, since P1 and P2 (exit code on a failed step, message without network) are unverified. The working copy is mounted as is (T017 not run).
- `wp-minimum` keeps the minor pin `6.5`; whether Playground accepts `6.5.15` was not checked (T020).
- PHPUnit: `PlaygroundLabFixturesTest` runs with `@runTestsInSeparateProcesses` and loads its classes in `setUp()`, because `tests/helpers/delivery-resilience-doubles.php` and `consent-mode-settings-stub.php` declare doubles with the same class names and the real classes would otherwise leak into other test files. Its forbidden-token list spells the PHPStan suppression tag as a concatenation, so the quality ratchet does not count the list as a suppression.

### Risks found while reading the code (for T021)

- `Server_Side\Settings::get()` memoizes the delivery option in a function-static variable for the request. If anything reads it during WordPress boot, before the fixture's `update_option()`, the `delivery-no-endpoint` and `delivery-marker-endpoint` cases see the earlier value and fail. Not visible without a run; if it happens it is a finding to record, not an expectation to change.
- Whether mounting over `wp-content/mu-plugins` hides Playground's own mu-plugins was not checked beyond the spec's probe, which loaded a mounted mu-plugin successfully.

### Open for the maintainer (carried from plan.md)

- Q1: the step in `quality-gates.yml` was added without an ADR (spec A6: a test, not a new gate; `REQUIRED_CI_COMMANDS` unchanged). Q2, Q3 and Q5 unchanged.
- Hand-over to 045 and 048 unchanged (see above).


### QA pass (after the implementation)

Bugs found and fixed, each with a test that fails on the implementation commit (checked in a scratch copy with the earlier `run.sh` and `lab.js`):

- `run.sh` ran every command of the per-case loop with the loop's case list as standard input. A Playground CLI (or `npx`) that reads standard input swallowed the remaining cases: only the first case got a line and the run exited 0 (SC-004). Every command in the loop now reads `/dev/null`. Test: the gate's runner dry run, whose stub CLI drains standard input.
- `CT_LAB_OUT` reaching the repository through a symbolic link was created before the physical check, and a repository reached through a link (the runner started by a linked path, such as `/tmp` on macOS) was not recognised at all, so the runner wrote inside it (FR-020). The repository's physical path is now compared too, and the out directory's deepest existing ancestor is resolved before `mkdir`.
- `--evidence` read every result file under `CT_LAB_OUT`, so with a reused directory and a subset of scenarios it reported results of an earlier run as this run's (FR-020, SC-006). `run.sh` now writes `cases-run.txt` and passes it to `lab.js evidence --ran`; a supported case outside it is `NOT RUN`.
- `checkResult()` read `lab.error = storage_not_ready` before checking that the result belongs to the case, so a result file of another case could fail this one. A result for another case is now an environment failure in every branch; a lab error without a case id (raised before the case was read) stays one too.

Tests added: the gate runs `run.sh` with a stub CLI on `PATH` (FR-018, FR-019, FR-020: line formats, exit 0, 1 and 2 with 2 winning, unsupported cases listed and not booted, the pinned CLI and the three mounts, refusals before any boot, evidence of the run just made); FR-016 content checks (integration states, the doctor's sections, clamps, redaction markers, the schema-6 case); `renderEvidence` with a run list. Scenario addition: the `integrations` cases on `woocommerce` and `forms-cf7` assert `items.<n>.key` and `items.<n>.state` (`detected_not_runtime_tested` with `empty`, `runtime_observed` with `baseline`), which FR-016 names and the cases only implied; PHPUnit checks the indexes against `Setup_Detector::detect_forms()` and `Integrations_Service::DETECTOR_PLATFORMS`. PHPUnit also checks the result-file contract of `ct_lab_output()` (FR-011).

Still not testable offline: the fixture's seeding and the operation call (`ct_lab_seed()`, `ct_lab_run()` with `CT_LAB` defined) need WordPress and a database; they are exercised only by a lab run (T017 to T023).
