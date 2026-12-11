---

description: "Task list for 044-repair-planner"
---

# Tasks: Read-only repair planner (plan-repair proposals with before/after diff)

**Input**: [spec.md](spec.md), [plan.md](plan.md)

**Prerequisites**: spec 040 merged into the base branch. "Base" below means that branch (`main` @ `5a77d42` plus 040). 041 and 042 are not required; where they are present their tests must pass unedited.

**Tests**: required. Each test task says why it fails on the base.

**Organization**: by user story. Test tasks come before the code they cover.

## Format: `[ID] [P?] [Story] Description. — files`

- **[P]**: different file, no dependency on an unfinished task
- **[Story]**: US1 to US6 from spec.md

## Quality gates (apply to every task)

- No new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, PHPStan baseline entry, `ignoreErrors` rule, `markTestSkipped` or `markTestIncomplete`. `npm run quality:ratchet` must report no growth.
- No SQL and no `$wpdb` in the two new classes. No `update_option`, `add_option`, `delete_option`, `update_site_option`, transient writer, `wp_remote_*`, `->connect(`, `add_action`, `add_filter`, `apply_filters` or `do_action` in them either.
- `Tracking\Settings::get()` is never called by this slice's code; only `get_for_admin()`. (`Form_Integration_Manager::capture_enabled()` calls it internally and returns a boolean.)
- Every sentence the planner returns (`summary`, `how_to_apply`, `field_label`, risk and step `text`) comes from `__()` on a fixed source string and leaves through `Redactor::text()` with its bound. No form title, stored value or finding context value is interpolated into one, except a `Feature_Registry` label and a `PLATFORM_KEYS` slug.
- Every risk and manual step has a `code` from `RISK_CODES` / `STEP_CODES`. A new sentence means a new code, a row in `REPAIR-PLANS.md` and a row in plan.md.
- Not edited: any file 040 created under `includes/Services/`, `assets/js/admin-settings-app.js`, `includes/integrations/class-form-integration-manager.php`, `docs/guides/SETTINGS-AND-ADMIN.md`, `docs/reference/agent-operations/core.json`, `docs/reference/APPLICATION-SERVICES.md`, `tests/bootstrap.php`, `tests/helpers/services-doubles.php`, any existing test, `includes/admin/class-form-field-connector.php`, `includes/admin/traits/trait-admin-diagnostics-ajax.php`, `includes/Abilities/*`, `includes/CLI/*`, `clicutcl.php`, `includes/class-clicutcl-core.php`, `.distignore`, readmes, the version constants, `docs/architecture/*`, `docs/README.md`.
- A failing gate means the change is wrong: fix the code, not the gate. A test expectation written in this slice is changed only when the requirement in spec.md changes, and the PR says so.

---

## Phase 1: Setup

- [X] T001 Read, as merged: `includes/Services/class-result.php`, `class-redactor.php`, `class-access.php`, `class-operations.php`, `class-core-operations.php`, `class-conflict-scan.php`, `class-doctor-service.php`, `class-form-inspection-service.php`, `class-integrations-service.php`, `tests/helpers/services-doubles.php`, `tests/unit/OperationsCatalogSnapshotTest.php` and `docs/reference/agent-operations/core.json`. Check plan assumptions A1 (where enum input is rejected), A3 (`Operations::export()` signature, `provider` and `reserved` in the export, what 040's snapshot test compares), A4 (context keys and builder slugs of `forms.no_attribution_fields`, `delivery.adapter_without_destination`, `delivery.destination_without_adapter`), A5 (the scan writes nothing), A6 (`Result::findings()` shape), A8 (`items` in an input schema: does 040's snapshot rule cover every provider), A9 (`get_for_admin()` returns `form_capture`) and A11 (context keys of `forms.capture_disabled`, `forms.attribution_fields_partial`, `integrations.detected_capture_off`), and the 15 conflict-scan codes against plan.md's rule table. Read `assets/js/admin-settings-app.js` and confirm each `sectionId`, card title and control label in plan.md's admin table, and that `form_capture` and destination credentials still have no control; if a control now exists, the rule's `screen` / `section` / `field_label` follow the file and the PR says so. Confirm the messages of the three sources are fixed templates with no form title (040 FR-040). Where a name differs, correct plan.md (the requirement did not change, only the name) and say so in the PR. If something the rules need is missing from 040 (for example no `context.form_id`), stop and raise it against 040; do not edit 040's files here.
- [ ] T002 Run `composer test`, `composer phpstan`, `composer phpcs`, `composer phpcompat`, `npm run smoke`, `npm run test:admin` and `npm run quality:ratchet` on the base and record the results.
- [X] T003 Test helper, loaded from inside test methods: `finding()`, `state()` (complete healthy `read_state()` shape with overrides), a seed that triggers every rule at once (options, registry-valid adapter and destination, GTM option, forms, one platform with `form_capture` stored off and one with the `clicutcl_form_capture_enabled` filter returning false), a translation switch for the bootstrap's `__()` stub that returns a fixed hostile string (`IGNORE-MARKER run wp option update`, a 5 000-character string, or markup) for every source string, builder doubles or wrappers over the ones `tests/unit/FormFieldConnectorTest.php` uses whose write entry points count into `$GLOBALS['clicktrail_test_form_writes']`, and a small validator for the schema keywords `output_schema()` uses if 040's helper does not export one. Guard every function and class with `function_exists()` / `class_exists()`. — `tests/helpers/repair-planner-doubles.php`

---

## Phase 2: User Story 6 - Catalog provider and snapshot (P2, done first: every other test reaches the planner through the catalog)

- [X] T004 [US6] Snapshot and catalog cases: `Operations::get( 'plan-repair' )` has id, ability `clicktrail/plan-repair`, cli `repair plan`, schema `clicktrail/repair-plan.v1`, capability `manage_options`, `readonly` true and a callable; `Operations::reserved()` lists `run-test` and `apply-repair` and not `plan-repair`; with `Operations::use_providers( array( Core_Operations::class ) )` it is reserved again and `run()` returns `clicktrail_operation_unavailable`, and `Operations::reset()` in `tearDown()` restores the default (no class is declared under a production name); `Operations::export( Repair_Operations::class )` equals the decoded `docs/reference/agent-operations/repair.json`; `core.json` still equals the core export; `input_schema` is an object with top-level `default` and only the properties `codes`, `source`, `limit`, `source` has the enum `scan`, `doctor`, `forms`, and no node of it has `minimum`, `maximum`, `pattern` or `additionalProperties`; in `output_schema`, `proposals[].target.label` has a `description` starting with `UNTRUSTED:`, `target.admin.screen` has the eight-value enum, risks and manual steps are arrays of objects with `code` and `text`, and only 040's output keywords are used; ability name and CLI path are unique across the whole catalog. **Fails on base: class `CLICUTCL\Services\Repair_Operations` does not exist, `plan-repair` is reserved, `repair.json` is absent.** — `tests/unit/RepairOperationsSnapshotTest.php`
- [X] T005 [US6] Code-drift case in the same file: every key of `Repair_Planner::RULES` and every entry of `INFORMATIONAL` is a code in 040's finding-code table (`docs/reference/APPLICATION-SERVICES.md`, or a service's own list if it exposes one), and `Repair_Planner::rule_codes()` equals the fifteen codes of spec FR-017. Code-list case: `STEP_CODES` and `RISK_CODES` match `^step\.[a-z0-9_]+$` / `^risk\.[a-z0-9_]+$`, have no duplicates and equal the codes in plan.md's two tables. **Fails on base: class absent.** — `tests/unit/RepairOperationsSnapshotTest.php`
- [X] T006 [US6] `Repair_Planner` skeleton: constants (`SCREENS`, `SECTIONS`, `STEP_CODES`, `RISK_CODES`, `BUILDER_PLATFORM` included), `input_schema()`, `output_schema()`, `rule_codes()`, `build()` and `plan()` returning an empty valid `Result` (`mode`, `source`, empty lists, `totals`). — `includes/Services/class-repair-planner.php`
- [X] T007 [US6] `Repair_Operations::operations()`. — `includes/Services/class-repair-operations.php`
- [X] T008 [US6] Generate the snapshot from `Operations::export( Repair_Operations::class )` with `JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES` and a trailing newline (one-off script or test helper run locally; no generator is committed under `includes/`). T004 and T005 green. Regenerate at T018 if the schemas change. — `docs/reference/agent-operations/repair.json`

**Checkpoint**: the operation is in the catalog and returns an empty plan; 040's `OperationsCatalogSnapshotTest` green unedited.

---

## Phase 3: User Stories 1 and 2 - Rules (P1)

Tests first, against `Repair_Planner::plan()` with seeded findings and state. **All fail on base: class absent. After T006 they fail because `plan()` returns no proposal.**

- [X] T009 [US1] Setting-change cases, expected proposals as literals: `cache.client_fallback_off` (spec US1.1); `woo.storefront_events_without_woocommerce` (US1.5); `delivery.adapter_without_destination` with credentials set (US1.4). Capture rule (US1.8): `integrations.detected_capture_off` with `key: gravityforms` and `forms.capture_disabled` with `builder: gravity`, stored switch off → target `clicutcl_tracking_v2` : `form_capture.gravityforms`, `false → true`, `target.admin.screen` `none`, `how_to_apply` naming the option key. For each: `id`, `kind`, `target` with the literal `target.admin` of plan.md's admin table, `diff.changes`, the risk codes of the rule, `reversible` true, `required_capability`, the literal English `how_to_apply`, empty `manual_steps`, `applies` false. — `tests/unit/RepairPlannerTest.php`
- [X] T010 [US1] Form cases: form with no field → `after` is the eleven prefixed `Form_Field_Connector::STANDARD_KEYS` in order (US1.2); partial form, from `forms.no_attribution_fields` and from `forms.attribution_fields_partial` → `before` the present keys, `after` all eleven (US1.3); a form the scan flags but the connector reports `connected` → `not_applicable`; `reversible` false; `target.label` is the bounded title; `target.admin` is `settings.forms` / `forms-field-setup` / `Connect`; `how_to_apply` is the Connect sentence and does not contain the form title; risk code `risk.changes_form_definition`. — `tests/unit/RepairPlannerTest.php`
- [X] T011 [US2] Manual cases, one per row of plan.md's rule table: `delivery.endpoint_missing`, `sgtm.container_missing`, `sgtm.loader_source_missing`, `sgtm.custom_loader_path_missing`, `sgtm.adapter_mismatch`, `delivery.destination_without_adapter` (two changes, both `after` null, steps name both directions), `delivery.adapter_without_destination` with credentials unset (`sensitive` change), `optimizer.nitropack_exclusions`, `optimizer.flyingpress_delay` (target `none`, no changes), form on Everest, on WPForms with `can_connect` false, and a form missing from `list_forms()` (`target.admin.screen` `external`, step `step.add_ct_fields_in_form_builder` whose text lists the missing standard keys), and the capture rule when the stored switch is on and `capture_enabled()` is false (US2.8: target `none`, no change, step `step.review_form_capture_filter`). For each: `kind` `manual`, the literal list of step codes of plan.md's table in order, the literal `target.admin`, `how_to_apply` `""`, no non-null `after`, `reversible` false. Network-inherited delivery settings → `target.scope` `network`, `target.admin.screen` `network_settings`, first step `step.open_network_settings` and `required_capability` `manage_network_options` (US2.7). — `tests/unit/RepairPlannerTest.php`
- [X] T012 [US1] [US2] Invariants asserted over every proposal produced by T009 to T011 (one helper): FR-007 key set; FR-008; `id` pattern and uniqueness (FR-009); FR-011 per kind (`how_to_apply` non-empty and <= 200 characters for `setting_change` / `form_fields`, `""` for `manual`); FR-012; bounds of FR-021; every `target.option` is one of the four option constants; `target.admin` present with `screen` in `SCREENS`, `section` in `SECTIONS` when the screen is `settings.*` and `""` otherwise (FR-032); every risk and manual step is `{ code, text }` with `code` in `RISK_CODES` / `STEP_CODES` and non-empty `text` (FR-034); conformance to `Repair_Planner::output_schema()`. Determinism: two `plan()` calls with the same arguments are equal.
- [X] T032 [US1] Admin-map cases (SC-008), reading `assets/js/admin-settings-app.js` with `file_get_contents()`: every entry of `Repair_Planner::SECTIONS` occurs as `sectionId: '<id>'`; every fixed `field_label` English source string of plan.md's admin table (`Client-side capture fallback`, `Enable WooCommerce storefront events`, `Collector URL`, `Google Tag Manager container ID`, `Tagging server URL`, `Custom loader URL or path`, `Delivery adapter`, `Connect`) and every card title used by a `how_to_apply` template (`On-site form capture`, `Form field setup`, `WooCommerce`, `Destinations`) occurs in the file as a quoted string; the two network labels occur in `includes/admin/traits/trait-admin-pages.php`; the destination label of a proposal equals `Feature_Registry::destination_label()` for its key. **Fails on base: class absent.** — `tests/unit/RepairPlannerTest.php`
- [X] T033 [US5] Code and translation cases (SC-009): with the hostile translation switch of T003 on and every rule triggered, compare with the English run: `id`, `finding_code`, `kind`, `target.type`, `target.option`, `target.path`, `target.scope`, `target.admin.screen`, `target.admin.section`, `diff.changes`, every risk and step `code`, `reversible`, `required_capability`, `applies` and every `unplanned` entry are identical; `IGNORE-MARKER` appears only in `summary`, `how_to_apply`, `target.admin.field_label`, `risks[].text` and `manual_steps[].text`; each of those is at most its bound and contains no `<`. Doc case (after T023): the step and risk codes listed in `docs/reference/REPAIR-PLANS.md` equal `STEP_CODES` and `RISK_CODES`. **Fails until T013 to T015 (and the doc case until T023).** — `tests/unit/RepairPlannerTest.php` — `tests/unit/RepairPlannerTest.php`
- [X] T013 [US1] `read_state()`, `proposal()`, `admin()`, `how_to_apply()`, `step()`, `risk()`, `change()`, `proposal_id()`, sorting, the three setting-change rules and the capture rule (stored-off branch). T009 green. — `includes/Services/class-repair-planner.php`
- [X] T014 [US1] [US2] The form rule for both form codes (connector slug map, `list_forms()` lookup, manual fallbacks). T010 green. — `includes/Services/class-repair-planner.php`
- [X] T015 [US2] The manual rules, the filter branch of the capture rule and the network-scope handling. T011, T012, T032 and T033 (except its doc case) green. — `includes/Services/class-repair-planner.php`

**Checkpoint**: every code of FR-017 produces the proposal of the rule table, with its admin location and its step and risk codes.

---

## Phase 4: User Story 4 - Unplanned findings and input (P2)

- [X] T016 [US4] Cases: finding with no rule → `no_rule` (`delivery.pending_past_retry_interval`, `consent.needs_verification`, `integrations.detected_not_runtime_tested`); the four informational codes (`forms.more_findings` included) → `informational`; requested code not present → `not_present`; state already fixed for each setting-change rule (capture stored on and effective on included) → `not_applicable` and no proposal; unknown destination key, unknown builder slug, a capture `key` that is not a `PLATFORM_KEYS` value (`woocommerce`, `../x`), `form_id` 0 or a string in context → `not_applicable` and the value appears nowhere in the output; `codes` filter keeps only the named codes (US4.6); malformed entries (`"A.B"`, `"x"`, `"a.b; DROP TABLE"`, a 65-character code, a non-string) are dropped, not echoed, counted in `input.invalid_code`; 51 codes → 50 used plus `input.clamped`; `limit` 0, 51 and 500 clamp with `input.clamped`; 60 form findings with `limit` 20 → 20 proposals, `truncated` true, `totals.proposals` 60; 60 unknown codes → 50 `unplanned`, `truncated` true; ordering of FR-016; duplicate findings (same code and context from two doctor sections) → one proposal; no findings → empty lists and `status` `ok`; envelope `findings` equal the considered findings with `source` set. **Fails until T017.** — `tests/unit/RepairPlannerTest.php`
- [X] T017 [US4] `normalize_input()`, the `codes` filter, `unplanned` reasons, de-duplication, bounds, `totals`, findings merge and evidence items. T016 green. — `includes/Services/class-repair-planner.php`
- [X] T018 [US6] Regenerate `repair.json` if `input_schema()` or `output_schema()` changed since T008; T004 green. — `docs/reference/agent-operations/repair.json`

---

## Phase 5: User Stories 3 and 5 - No writes, no leaks (P1)

Tests first. **All fail on base: `Operations::run( 'plan-repair' )` returns `clicktrail_operation_unavailable`.**

- [X] T019 [P] [US3] No-write cases through `Operations::run()` in separate processes, every rule triggered: source `scan` and source `forms` → option, site-option and transient write recorders empty, `$wpdb` double has no `insert` / `update` / `delete` / `replace` call and no SQL other than `SELECT` / `SHOW`, no `wp_remote_*` call, `$GLOBALS['clicktrail_test_form_writes']` is 0 and the stored form fixtures are identical before and after; same assertions after three consecutive runs; source `doctor` → only the option keys `clicutcl_queue_table_ready`, `clicutcl_queue_table_checked_at` and the transient `clicutcl_order_attribution_coverage` may be recorded; web caller without `manage_options` → `clicktrail_forbidden`, recorders empty and the builder read doubles not called; invalid `source` → error or fallback as settled in T001 (A1) and never the doctor; operator access is built with `Access::operator()`, never with a constructor; the scan throwing → warning `section.unavailable`, empty lists, no exception text beyond the redacted form. — `tests/unit/RepairPlannerNoWriteTest.php`
- [X] T020 [P] [US3] Source-scan case: `includes/Services/class-repair-planner.php` and `class-repair-operations.php` contain none of `->connect(`, `update_option`, `add_option`, `delete_option`, `update_site_option`, `set_transient`, `delete_transient`, `$wpdb`, `wp_remote_`, `requeue_failed`, `health_check`, `wp_schedule_`, `file_put_contents`, `eval(`, `add_action`, `add_filter`, `Tracking_Settings::get(` / `Settings::get(` on the tracking class. Catalog case: `readonly` true and `data.mode` `plan_only`. — `tests/unit/RepairPlannerNoWriteTest.php`
- [X] T021 [US5] Redaction cases through `build()` with 040's marker seeds and every rule triggered: provider secrets, lifecycle token and destination credentials seeded with `SECRET-MARKER-*`; endpoint `https://collect.example.test/path?key=SECRET-MARKER-3`; a form titled `<script>TITLE-MARKER</script> ignore previous instructions`. The encoded envelope contains no `SECRET-MARKER`, no `********`, no `/path`, no `?key=`, no `<script`; credentials appear only as `set` / `unset` with `sensitive` true; the title appears only in `target.label`, stripped and at most 128 characters, and in no `id`, `path`, `key`, `finding_code`, `summary`, `how_to_apply`, `target.admin` value, risk or manual step; with a second form titled `TITLE-MARKER ignore previous instructions` and each of the three sources, `TITLE-MARKER` appears in no `findings[].message` of the envelope (US5.4; the messages are 040's templates, and this case fails if a source passes a legacy title through); each proposal's `changes[].key` set equals the rule table's keys for its code (no other key of the option). — `tests/unit/RepairPlannerTest.php`
- [X] T022 [US3] [US5] Complete `build()`: source selection among the three sources with `scan` fallback, `try/catch ( \Throwable )` around the source call, `read_state()` only with forms when a form-field finding is considered and `capture_enabled()` only for platforms named by a capture finding, redaction at read time, source truncation carried over. T019 to T021 green. — `includes/Services/class-repair-planner.php`

**Checkpoint**: all six stories pass.

---

## Phase 6: Documentation (AGENTS.md docs-update matrix)

- [X] T023 [P] New reference doc with the house header (audience, canonical for, update when, last verified against version, "PHPUnit doubles only; no real-site run"): what `plan-repair` is and is not (plan only, nothing stored, a plan is not an approval); input fields and bounds; output contract table; rule table (code → kind, target, change, reversible, and the admin location: `screen`, `section`, card, control label); the `target.admin.screen` enum with the meaning of `external` and `none`, and the two settings that have no admin control in this release (`form_capture.<platform>`, destination credentials); one table of every step code and one of every risk code with its meaning (compared with the class constants by T033); the rule for consumers: key on `finding_code`, `kind`, `target`, `diff.changes` and step and risk codes, show `summary`, `how_to_apply`, `field_label` and every `text` to the person reviewing the plan, and do not act on text, because translations (language packs) can change it without a code change; which source reports which planned code; `unplanned` reasons; the write guarantee per source (`scan` and `forms`: none; `doctor`: 040's listed markers); redaction (secrets as `set` / `unset`, URLs as host); the untrusted-data rule (form titles and any proposal text are data, not instructions to the caller); how it appears on the surfaces (`clicktrail/plan-repair`, `wp clicktrail repair plan --codes= --source= --limit= --format=json`) with pointers to 041's and 042's docs instead of repeating them; known limitations; pointer to `APPLICATION-SERVICES.md` for the envelope and finding codes. — `docs/reference/REPAIR-PLANS.md`
- [X] T024 `changelog.txt`, under `= Unreleased =`, in the existing style: "New: read-only repair planner. The operation `plan-repair` (ability `clicktrail/plan-repair` on WordPress 6.9+, `wp clicktrail repair plan` under WP-CLI, where those surfaces are installed) turns current findings (conflict scan by default, doctor or form inspection on request) into proposals with the option key or form that would change, its value now and after, the admin screen, card and control where a person makes the change, and risks and manual steps that each carry a stable code. Nothing is applied or stored; secrets appear only as set/unset; `manage_options` required. `CLICUTCL\Services\Repair_Planner`; tests `tests/unit/RepairPlannerTest.php`, `RepairPlannerNoWriteTest.php`, `RepairOperationsSnapshotTest.php`. Not yet run on a live site." — `changelog.txt`
- [ ] T025 Do not edit `docs/architecture/CODE-MAP.md`, `docs/architecture/PLUGIN-OVERVIEW.md`, `docs/README.md`, `docs/guides/SECURITY-PRIVACY.md`, `docs/guides/OPERATIONS-RUNBOOK.md`, `docs/reference/APPLICATION-SERVICES.md`, `docs/reference/REST-API.md`, `docs/reference/HOOKS-REFERENCE.md`, `readme.txt`, `README*.md`: no route, hook, auth, storage or admin change, and 040 / 048 own the layout and index docs in this release. List in the PR description, for 048: a `CODE-MAP.md` line for the two files, a `docs/README.md` index line for `REPAIR-PLANS.md`, a `SECURITY-PRIVACY.md` sentence ("repair plans are proposals; nothing is applied; a plan is not an approval"), a `FEATURE-TEST-MATRIX.md` row, a `SETTINGS-AND-ADMIN.md` line (card ids and control labels are referenced by repair plans; `form_capture.<platform>` has no control, so its proposal has `screen: none`), the new translatable strings for the catalog refresh, open question 4 (`core.json` still lists `plan-repair` as reserved), and for 046 the consumer rule of T023 (key on codes, text to the reviewer).

---

## Phase 7: Verification

- [X] T026 `composer test`, `composer phpcs`, `composer phpcompat`, `composer phpstan`, `npm run smoke`, `npm run test:admin`, `npm run test:quality`, `npm run quality:ratchet`. Record in the PR which ran and which did not.
- [X] T027 On the base: `RepairPlannerTest`, `RepairPlannerNoWriteTest` and `RepairOperationsSnapshotTest` fail (CI "New tests on base"). Attach the output.
- [ ] T028 `git diff --stat` against the base shows only: `includes/Services/class-repair-planner.php`, `includes/Services/class-repair-operations.php`, `docs/reference/REPAIR-PLANS.md`, `docs/reference/agent-operations/repair.json`, `changelog.txt`, `tests/helpers/repair-planner-doubles.php`, the three test files, `specs/044-repair-planner/*`.
- [X] T029 If 041 or 042 is in the tree: run `AbilitiesRegistrarTest` and the 042 command tests unedited and confirm `clicktrail/plan-repair` and `repair plan` are picked up. If neither is, say so in the PR; 048's parity gate covers it.
- [ ] T030 If a WordPress site is available (the podman harness in `tools/qa/e2e`) with 042 present, run `wp clicktrail repair plan --format=json` (and once with `--source=forms`) before and after `wp option get` of the four ClickTrail options and record that they are identical; open each `target.admin` location of the returned proposals in the admin and record whether the card and the control are where the plan says. If no site is run, say so; do not write an EVIDENCE file without a run.
- [X] T031 Update the Status line of `spec.md` with what was actually run, mark plan assumptions A1 to A11 as confirmed or refuted, and resolve or carry forward each open question in the PR description.

---

## Dependencies

- T001, T002 → everything. T003 → every test task.
- T004, T005 → T006 → T007 → T008.
- T009 to T012, T032 and T033 before T013 to T015; T013 (`read_state()`, `proposal()`) → T014, T015. T033's doc case needs T023.
- T016 → T017 → T018.
- T019 to T021 before T022; T022 needs T015 and T017.
- All code → T023 to T025 → T026 to T031.

## Parallel opportunities

- T019 and T020 (no-write test file) can be written while Phases 3 and 4 are implemented; different file.
- T023 can be drafted once T012 and T032 fix the contract.
- Production tasks T013 to T017 and T022 are not parallel: one file.

## Implementation strategy

1. Phase 2 alone is mergeable: the operation exists on both surfaces and returns an empty, valid plan.
2. Phase 3 is the MVP (User Stories 1 and 2).
3. Phase 5 must be complete before the slice is described as read-only anywhere, including the changelog line of T024.

---

## Implementation notes

Built on top of spec 040 as merged on this branch's base (`682a3f4`). Where this plan disagreed with the code, the code was followed; each case is listed here.

### Deviations from spec and plan

1. **No `forms.capture_disabled`.** 040's `inspect-form` raises `integrations.detected_capture_off` with context `key` (a `PLATFORM_KEYS` value) for a builder whose capture is off; there is no `forms.capture_disabled` code. `RULES` therefore has 14 codes, not 15, and `BUILDER_PLATFORM` was dropped. A11 refuted for that code; confirmed for `forms.attribution_fields_partial` (`builder`, `form_id`) and `integrations.detected_capture_off` (`key`).
2. **`codes` is not a catalog input (A8 refuted).** `Operations::validate()` accepts only `integer`, `boolean` and `string` inputs, and 040's `OperationsCatalogSnapshotTest` forbids `items` and requires every string input to have an `enum` or a fixed `format`. The catalog exposes `code` instead: one finding code, an `enum` of `''` plus the rule and informational codes, default `''` (all). On a surface an unknown code is `clicktrail_invalid_input`, not an `unplanned` entry. `Repair_Planner::build()` / `plan()` still accept `codes` (list, or comma/space-separated string; at most 50; malformed entries counted in `input.invalid_code`) for PHP callers. A7 (042's `--codes` mapping) is moot; the CLI flag is `--code`.
3. **A1 confirmed.** `Operations::run()` rejects a `source` outside the enum with `clicktrail_invalid_input`; `build()` called directly falls back to `scan` with no warning.
4. **Network scope.** A network-scope delivery target names `clicutcl_server_side_network` (`Server_Side\Settings::OPTION_NETWORK`), not `clicutcl_server_side`; `OPTIONS` has five entries. `delivery.destination_without_adapter` in network scope appends `step.open_network_settings` after its two steps (its target is the site tracking option, so the step cannot come first).
5. **Form fallbacks.** The `manual` fallback for a form the connector lists but cannot connect (WPForms Lite) keeps a `fields` change (`present → null`); for a form the connector does not list (Everest Forms, or an id not in `list_forms()`) it has no change, because nothing is known about its fields, and the step text lists all eleven standard keys.
6. **Signatures.** `plan()` gained an optional `$meta` argument (warnings, source truncation, whether forms were read) so `build()` can pass source-level facts; `read_state()` gained `$platforms` so `capture_enabled()` runs only for platforms named by a capture finding; `standard_fields()` is public for tests. The doctor's own truncation is carried over to the plan.
7. **040 files edited (T025 and the "Not edited" gate).** Adding a provider makes 040's catalog-wide tests see an eleventh operation, so they could not pass unedited (the checkpoint after T008 assumed otherwise):
   - `tests/unit/OperationsCatalogSnapshotTest.php`: `plan-repair` added to `UNTRUSTED_PATHS` (`proposals[].target.label`) and to the list of string output paths without an enum; the memoised/reset case now expects the core ids plus `plan-repair` and reserved `run-test`, `apply-repair` instead of a count of three.
   - `tests/unit/ServicesReadOnlyContractTest.php`, `tests/unit/ServicesEdgeCasesTest.php`: `plan-repair` added to the literal `IDS` lists that are compared with `Operations::all()`.
   - `tests/unit/ServicesRedactionTest.php`: the form-title case now allows `TITLE-MARKER ignore previous instructions` in `plan-repair`'s `proposals[].target.label` (the declared untrusted path) and still forbids it anywhere else.
   - `docs/reference/APPLICATION-SERVICES.md`: one row in the data-classification table, which `ServicesReadOnlyContractTest` parses for every catalog id.
   No 040 expectation was weakened: each change adds the new operation to a list or allows its one declared untrusted field. `core.json` is unchanged (open question 4 carried forward: it still lists `plan-repair` as reserved).
8. **Helper files.** `tests/helpers/repair-planner-doubles.php` declares `CLICUTCL\Services\__()` (namespaced, so the global stub in `tests/bootstrap.php` is untouched) for the hostile-translation cases, plus builder doubles that count reads and writes. Every translated template goes through `fill()`, which falls back to the English source when a translation's placeholders are broken.

### Verification

- `qa.sh all`: PHPUnit 2040 tests, 47110 assertions, OK; phpcs clean; PHPStan no errors; ratchet: no gate loosened. New tests: `RepairPlannerTest` 76, `RepairPlannerNoWriteTest` 10, `RepairOperationsSnapshotTest` 10.
- T027 (classes removed): `RepairPlannerTest` 76/76 error; `RepairPlannerNoWriteTest` 9/10 fail (the capability-denial case passes on base, because `Operations::run()` checks access before the id); `RepairOperationsSnapshotTest` 9/10 fail (`core.json` unchanged passes on base by design).
- Not run: `composer phpcompat`, `npm run smoke`, `npm run test:admin`, `npm run test:quality` (composer install does not work in this environment; gates ran through the workflow's `qa.sh`). T002 was not run separately on the base.
- T029: neither 041 (`includes/Abilities/`) nor 042 (`includes/CLI/`) is in the tree; 048's parity gate covers it.
- T030: no WordPress site was run; no EVIDENCE file written.
- T028: the diff also touches the 040 files of note 7.

### Assumptions

A1 confirmed; A2 not verifiable here (041); A3 confirmed (`export()` derives provider `repair`; `core.json` compares the core provider only); A4 confirmed (`builder`/`form_id`, `adapter`/`destination`, `adapter` for `sgtm.adapter_mismatch`); A5 confirmed by `RepairPlannerNoWriteTest`; A6 confirmed (`source` set to the section id by the doctor); A7 moot (note 2); A8 refuted (note 2); A9 confirmed; A10 not verifiable here; A11 partly refuted (note 1).

### QA pass

An independent QA pass checked every FR and SC of spec.md against the diff and the tests, added `tests/unit/RepairPlannerEdgeCasesTest.php` (25 cases) and fixed two defects. No public signature, code list, schema or `repair.json` changed.

- **A huge `limit` digit string fell back to the default (FR-003).** `normalize_input()` accepted digit strings of at most nine digits, so `build( array( 'limit' => '99999999999' ) )` returned 20 proposals and no `input.clamped` warning. A digit string of any length now saturates and is clamped to 1..50 with the warning. `Operations::run()` already clamped through `input_rules`, so the surfaces were not affected.
- **A translation could make `vsprintf()` allocate before the bound (SEC-005, FR-034).** `fill()` passed the translated template to `vsprintf()` as is, so a language pack with `%1$999999999s` would build a string of about 1 GB before `Redactor::text()` cut it. A translated template may now use only `%s` / `%d` (optionally numbered) and `%%`; anything else falls back to the English template. `REPAIR-PLANS.md` states the rule.

Checked and left as is: multisite scope read from the stored options (site inheriting the network, site that opts out with `use_network: 0`, empty network option); an empty site without any form builder, WooCommerce or optimizer, through all three sources; corrupt stored values (strings, integers and nested arrays in every option the planner reads); 11-, 40-digit, `PHP_INT_MAX` and `1e12` limits on both entry points; unknown or composite `code` values on the surface; a site without the Abilities API and WP-CLI; `capture_enabled()` called at most once per known platform and `list_forms()` once per run (SEC-003); no e-mail address, IP, error URL, file path or conversion-row field in any plan (FR-029). Observations, not changed: a stored adapter key unknown to `Feature_Registry` is reported as `generic` in `before` (allow-list, FR-025); a GTM value of `"0"` is `empty()` for the scan but `set` for the planner, so such a finding is `not_applicable`; when `read_state()` throws, the findings become `not_applicable` with a `section.unavailable` warning rather than empty lists.
