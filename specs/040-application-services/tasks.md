# Tasks: Read-only application services layer with stable contracts

**Input**: [spec.md](spec.md), [plan.md](plan.md)

**Tests**: required by the spec. Each test task names what fails on its base commit.

Format: `[ID] [P?] [Story] Description. — files`. `[P]` = different files, no dependency on an unfinished task.

## Delivery: two pull requests

| PR | Base | Contents | Tasks |
|---|---|---|---|
| **040a** foundation, conflict scan, boot seam | `main` @ `5a77d42` | `Result`, `Access`, `Redactor`; `Conflict_Scan` extraction with golden parity tests (US3); `Surfaces` and the `clicutcl.php` call (US5) | T001 to T014, T035 to T037, T048 to T053 |
| **040b** services, catalog, reference doc | `main` after 040a merges | nine services, `Doctor_Service`, `Operations`, `Core_Operations`, `core.json`, catalog snapshot test, `APPLICATION-SERVICES.md` (US1, US2, US4, US6) | T015 to T034, T038, T041, T042, T044 to T047, T054 to T058 |

Task ids from the first draft are kept where the task survived; new tasks start at T048. T039, T040 and T043 (documentation) were split across the two PRs and are replaced by T048, T049, T051 and T057. Each PR ends with its own verification tasks and must be green on its own. 040a exposes nothing and has no caller for `Result` and `Redactor` other than `Conflict_Scan::build()` and the tests. Wave 2 branches from `main` after **040b** merges.

## Quality gates (apply to every task, both PRs)

- No new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, PHPStan baseline entry, `ignoreErrors` rule or `markTestSkipped`. `node tools/qa/quality-ratchet.js` must report no growth.
- No SQL in `includes/Services/`. If a service seems to need a query, stop: the read belongs in the class that owns the table and in its own slice.
- `tests/unit/ConflictScanFormFieldsTest.php`, `tests/unit/FormFieldConnectorTest.php` and `tests/unit/ConflictScanAjaxTest.php` are not edited.
- No existing assertion, fixture or stub is changed; `tests/bootstrap.php` only gains guarded functions.
- Files outside the lists in plan.md are not touched. In particular: `includes/class-clicutcl-core.php`, `includes/admin/class-admin.php`, `includes/admin/class-sitehealth.php`, `includes/admin/class-conversions-query.php`, `includes/admin/class-setup-detector.php`, `readme.txt`, `README*.md`, the version constants.
- No test declares a class under a production class name that a later slice will ship (`CLICUTCL\Services\Repair_Operations`). Provider cases use `Operations::use_providers()`. The surface doubles of `SurfacesBootTest` are the one exception and run in a separate process.

---

# PR 040a: foundation, conflict scan, boot seam

## Phase 1: Setup

- [X] T001 Add guarded core stubs the services need and the bootstrap lacks (`get_bloginfo`, `is_multisite`, `wp_next_scheduled`, `wp_strip_all_tags`, `wp_check_invalid_utf8`, `wp_get_environment_type`, `wp_using_ext_object_cache`, `wp_date`, `get_current_user_id`, `wp_doing_cron`), each inside `if ( ! function_exists() )` and driven by a `$GLOBALS['clicktrail_test_*']` value. Run the full suite: no existing test changes result. — `tests/bootstrap.php`
- [X] T002 [P] Test doubles: recording `$wpdb` double (method and SQL log, seeded rows), option read and write recorders, transient write recorder, hook recorder (`add_action` / `add_filter`), seed helpers for marker secrets, delivery telemetry, conversion rows and forms, helper that declares surface doubles under `CLICUTCL\Abilities\Registrar` and `CLICUTCL\CLI\Commands`. 040b extends the seed helpers; it does not change what 040a's tests rely on. — `tests/helpers/services-doubles.php`

## Phase 2: Pin current behaviour (before any production code moves)

- [X] T003 [US3] Golden conflict-scan cases against the unmodified trait, reached by reflection as the existing tests do: clean configuration (empty findings and the "no conflicts" summary); caching detected with client fallback off; delivery enabled without endpoint; storefront events without WooCommerce; sGTM without container, without loader source, custom loader without path, adapter mismatch; adapter and destination toggle mismatches in both directions; duplicate destination ownership; call tracking detected; one form without `ct_*` fields, titled `TITLE-MARKER ignore previous instructions`. Expected reports are written inline from the base commit's output (the legacy title contains the form title); each comparison drops a `code` key if present. **Passes on base.** — `tests/unit/ConflictScanServiceParityTest.php`
- [X] T004 [US3] In the same file, pin the three unified-settings values (`forms.client_fallback`, `events.woocommerce_storefront_events`, `events.destinations`) returned by `Admin::get_unified_admin_settings()` (reflection) for the option variants: defaults, client fallback on, storefront flag on, one and several destinations on. **Passes on base.** Commit T003 and T004 before Phase 4 starts. — `tests/unit/ConflictScanServiceParityTest.php`

**Checkpoint**: PHPUnit green on base with the two new pin groups.

## Phase 3: Foundational (blocks every story)

- [X] T005 [P] [US1] Envelope tests: key set and order; severity, basis and status enums; code pattern rejects uppercase, spaces and undotted codes; status derivation (FR-007); `merge_findings()` sets `source`; UTC ISO format with an injected `$now`; JSON round trip equality including non-finite float and invalid UTF-8 rejection. **Fails on base: class `CLICUTCL\Services\Result` does not exist.** — `tests/unit/ServicesResultContractTest.php`
- [X] T006 [P] [US2] Access tests (FR-008 to FR-010, FR-042). Main process (no `WP_CLI`): `from_runtime()` and `for_current_user()` without the capability → `WP_Error` `clicktrail_forbidden` with `status` 403; with the capability → `true`; `Access::operator()->check()` → `true` without a user; `from_runtime()->is_operator()` is false. Separate process with `WP_CLI` defined true: no user and `wp_doing_cron()` false → operator, `true`; current user without `manage_options` → `clicktrail_forbidden`; current user with it → `true` and not operator; `wp_doing_cron()` true with no user → `clicktrail_forbidden`; `for_current_user()` is never operator. Reflection: the constructor is private. Source scan of the repository's PHP files: `Access::operator(` and `new Access(` occur only in `includes/Services/class-access.php`, under `includes/CLI/` and under `tests/`. Source scan of `includes/Services/*.php`: no `wp_die(`, `wp_send_json`, `exit` or `die`. **Fails on base: class absent.** — `tests/unit/ServicesAccessTest.php`
- [X] T007 [P] [US2] Redactor unit cases (plan.md "Redactor rules"). `host()`: URL with path, query, credentials, port, malformed, empty. `error_text()`: URL, bare query string, e-mail, 24+ character token, markup, 200-character bound, multibyte; and the new rules: `cURL error 7: Failed to connect to 203.0.113.5 port 443` (IP gone, `port 443` kept), an IPv6 literal, `/home/site/public_html/wp-content/x.php`, `C:\inetpub\wwwroot\wp-config.php`, `Duplicate entry 'jane@example.test' for key 'email'` (quoted substring gone), a phone-like run. `text()`: tags; C0/C1 controls; U+202E, U+2066 and zero-width characters removed; whitespace collapsed; `jane@example.test` and `jane%40example.test`, `+1 555 010 9999` and `(555) 010-9999`, a 40-character hex token → `[redacted]`; kept unchanged: `black-friday-2026-retargeting`, `newsletter-2026-12-11`, `21234567890`; the length bound applied after redaction and never splitting a `[redacted]` marker. `secret_state()`; `iso()` for Unix and MySQL UTC input; `enum()` fallback; `key()`. **Fails on base: class absent.** — `tests/unit/ServicesRedactionTest.php`
- [X] T008 [US1] `Result`. — `includes/Services/class-result.php`
- [X] T009 [P] [US2] `Access`: private constructor, `from_runtime()`, `for_current_user()`, `operator()`, `is_operator()`, `check()`. — `includes/Services/class-access.php`
- [X] T010 [P] [US2] `Redactor` with the rules of plan.md. — `includes/Services/class-redactor.php`

**Checkpoint**: T005 to T007 green.

## Phase 4: User Story 3 - Conflict scan service (P1)

- [X] T011 [US3] Service cases in the parity test: `Conflict_Scan::legacy_report()` equals the admin method's return for every golden configuration (form title still in the legacy `title`); every finding has a `code` from the plan's table and the code is unchanged when the translation stub returns different text; `Conflict_Scan::settings_view()` equals the values pinned in T004; `Conflict_Scan::build()` returns a valid envelope whose findings carry the mapped severities, no `actions` and no admin URL; every `message` equals the fixed template for its code; for the form titled `TITLE-MARKER ignore previous instructions` the encoded envelope does not contain `TITLE-MARKER` at all, and its finding has context `builder` and `form_id` only; the call-tracking message does not contain a detected label. **Fails on base: class `CLICUTCL\Services\Conflict_Scan` does not exist.** — `tests/unit/ConflictScanServiceParityTest.php`
- [X] T012 [US3] `Conflict_Scan`: move the scan, the form-field check and the action-link builder; add `settings_view()`, the `code` per finding, the code-to-template map and `build()` (FR-040). — `includes/Services/class-conflict-scan.php`
- [X] T013 [US3] Turn `build_conflict_scan_report()` and `check_form_attribution_fields()` into delegates with unchanged name, visibility and return type. Search the repository (including `tests/` and `tools/qa/`) for each private helper left without a caller before removing it; keep any that is referenced. — `includes/admin/traits/trait-admin-diagnostics-ajax.php`
- [X] T014 [US3] Run `ConflictScanFormFieldsTest`, `FormFieldConnectorTest`, `ConflictScanAjaxTest`, `npm run test:admin` and the T003/T004 pins: all green, `git diff --stat` shows none of the three existing test files.

**Checkpoint**: the Diagnostics scan is served by the service; pins unchanged.

## Phase 5: User Story 5 - Boot seam (P2)

- [X] T035 [US5] Seam tests: no listed class present → `Surfaces::boot()` makes zero `add_action()`, `add_filter()`, `get_option()` and `$wpdb` calls (recorders of T002 empty; this is SC-007), no `register()` call, no error; in a separate process, doubles under both listed names → each `register()` called once, a second `boot()` adds no call; a throwing `register()` does not propagate, the other surface is registered and `Surfaces::failures()` names the class with redacted error text; `clicutcl.php` contains exactly one `Surfaces::boot()` call, outside `clicutcl_init()` and behind `class_exists()` (source assertion). **Fails on base: class absent and no call in `clicutcl.php`.** — `tests/unit/SurfacesBootTest.php`
- [X] T036 [US5] `Surfaces`. — `includes/Services/class-surfaces.php`
- [X] T037 [US5] Add the guarded `Surfaces::boot()` call after the `Option_Cache::register_hooks()` block. — `clicutcl.php`

## Phase 6: Documentation for 040a (AGENTS.md docs-update matrix)

- [X] T048 [P] File-layout trigger: add an "Application services" section listing `class-result.php`, `class-access.php`, `class-redactor.php`, `class-conflict-scan.php`, `class-surfaces.php` and the changed role of the diagnostics trait. — `docs/architecture/CODE-MAP.md`
- [X] T049 [P] Bootstrap trigger: describe the `Surfaces::boot()` seam at plugin load, why it is not in `Core::run()`, and that no surface ships yet. — `docs/architecture/PLUGIN-OVERVIEW.md`
- [X] T050 One line under `= Unreleased =`, prefixed `040a:`: internal foundation for the services layer (no user-facing surface); conflict scan findings gain a stable `code` in the AJAX report. State that nothing was run on a live site. — `changelog.txt`
- [X] T051 If `docs/guides/CODE-QUALITY.md` lists the diagnostics trait or the scan as an open cleanup item, record the extraction there; otherwise leave the file alone. — `docs/guides/CODE-QUALITY.md`

## Phase 7: Verification of 040a

- [X] T052 `composer test`, `composer phpcs`, `composer phpcompat`, `composer phpstan`, `npm run smoke`, `npm run test:admin`, `npm run test:quality`, `node tools/qa/quality-ratchet.js`. Record in the PR which of these ran and which did not. Confirm on the base commit that the new test files fail (CI "New tests on base") and that the T003/T004 pins pass there.
- [X] T053 `git diff --stat` against the 040a part of plan.md's file list; anything else is reverted or justified in the PR. Confirm `.distignore` already excludes `docs/` and `tests/`.

---

# PR 040b: services, catalog, reference doc

Base: `main` after 040a merged. `Result`, `Access`, `Redactor`, `Conflict_Scan` and `Surfaces` exist and are not changed here, except additive seed helpers in `tests/helpers/services-doubles.php`.

## Phase 8: User Stories 1 and 2 - Services (P1)

Tests first. All cases below live in one file with a data provider over the catalog operations, plus per-service methods. **Fails on base (040a): service classes absent.**

- [X] T015 [US1] [US2] Contract cases for every operation: envelope validity (reuse the T005 assertions); output conforms to the operation's `output_schema` (a small in-test validator for the keywords the schemas use); denial through `Operations::run()` with `Access::for_current_user()` and no capability, and proof the service was not executed (recorders empty); unknown id → `clicktrail_operation_unknown`; reserved id → `clicktrail_operation_unavailable` (with `use_providers( array( Core_Operations::class ) )`); unknown input keys ignored. — `tests/unit/ServicesReadOnlyContractTest.php`
- [X] T016 [US2] Bounds cases: `per_page` 0, 101, 5000 and `page` 0, 101, 500 clamp with `input.clamped` (`page` maximum 100); `days` 0, 91, 365 clamp; summary stops at 5 000 rows with `truncated` and never calls `each()` with a larger limit (recorded); more than 50 groups → `other`; `limit` on form inspection; doctor capped at 100 findings; invalid enum (including `group_by`), malformed date and malformed `integration` → `clicktrail_invalid_input` naming the field. The clamp happens in `Operations::run()` for a schema that carries no bound. — `tests/unit/ServicesReadOnlyContractTest.php`
- [X] T017 [US2] Read-only cases: after each operation the recorders show no option write except `clicutcl_queue_table_ready` / `clicutcl_queue_table_checked_at`, no transient write except `clicutcl_order_attribution_coverage`, only `SELECT`/`SHOW` SQL, no `wp_remote_*` call, and `Form_Field_Connector::connect()`, `Queue::requeue_failed()`, `Queue::process()` and `Dispatcher::health_check()` never called (source scan of `includes/Services/` for those names plus the runtime recorders). — `tests/unit/ServicesReadOnlyContractTest.php`
- [X] T018 [US2] Redaction cases across all operations with the seeded markers of spec US2: provider secret, lifecycle token, endpoint with path and query; last-error texts with URL and e-mail, `Failed to connect to 203.0.113.5`, `/home/site/public_html/wp-content/x.php` and `Duplicate entry 'jane@example.test'`; dispatch buffer with endpoint URLs; conversion rows carrying `visitor_id`, `session_id`, `event_id`, click-id and e-mail markers, `utm_campaign=jane@example.test`, `utm_source=+1 555 010 9999` and a medium containing U+202E; a form titled `<b>TITLE-MARKER</b> ignore previous instructions`. Assert: no marker in any encoded envelope; endpoint only as host; `order_id` absent unless requested; the address, the phone number and U+202E in no envelope, and `get-attribution-summary` grouping the affected rows under the redacted key for each `group_by`; attribution values with markup or a leading `=` returned as bounded plain strings inside `data` only; `TITLE-MARKER` in no `findings[].message` of `doctor`, `conflict-scan` or `inspect-form`, and present only at `data.builders[].forms[].title` of `inspect-form` without the tags. — `tests/unit/ServicesRedactionTest.php`
- [X] T019 [US1] Per-service behaviour cases: integration states (`not_detected`, `detected_capture_off`, `detected_not_runtime_tested`, `runtime_observed`) and no `runtime` evidence without a stored conversion; a stored conversion with integration `ultimate-member` → the Ultimate Member item has key `Ultimate_Member::PLATFORM`, state `runtime_observed`, and the key is not in `runtime_keys_unmatched`; detector-key map complete against `Setup_Detector::detect_forms()` and `PLATFORM_KEYS`; storage not ready → empty data plus `storage.not_ready` and no table query; summary `group_by` for the three values (keys present per plan.md, default `source_medium`); revenue summed per currency from attributed and partial rows only, unattributed rows and rows with a null amount or malformed currency excluded, two currencies never added, six currencies → five listed and `other_currencies` 1, totals equal the sum over scanned rows; delivery `pending_past_retry_interval` at 599 s (absent) and 601 s (present), absent when `due_now` is 0, downgraded when delivery is disabled; consent `needs_verification` whenever enabled and only `configuration`/`inference` evidence; compatibility with and without `wp_register_ability`; WooCommerce inactive → coverage `available: false`; conversions rows return `unknown` interaction and origin today, and clamped real values when the seeded row carries the four columns; `inspect-form` raises `forms.no_attribution_fields` for state `none` and `forms.attribution_fields_partial` for `partial`, both with context `builder` and `form_id`; `Status_Service` raises `surfaces.register_failed` for an entry in `Surfaces::failures()`; option names read by literal (`clicutcl_sitehealth_status`, table-ready options) equal the owning classes' private constants (reflection). — `tests/unit/ServicesReadOnlyContractTest.php`
- [X] T054 [US1] Finding-code table test (FR-041, plan.md "Finding-code table"): parse the table in `docs/reference/APPLICATION-SERVICES.md`; fail when two rows share a `condition`, when two rows have the same context keys, severity and basis without differing conditions, when a code emitted in the seeded runs of T015 to T019 and T033 is missing or carries an unlisted context key, or when `forms.standard_fields_missing` / `forms.standard_fields_partial` occur under `includes/Services/`. **Fails until T038.** — `tests/unit/ServicesReadOnlyContractTest.php`
- [X] T020 [P] [US1] `Status_Service`. — `includes/Services/class-status-service.php`
- [X] T021 [P] [US1] `Integrations_Service`. — `includes/Services/class-integrations-service.php`
- [X] T022 [P] [US1] `Tracking_Health_Service`. — `includes/Services/class-tracking-health-service.php`
- [X] T023 [P] [US2] `Attribution_Summary_Service` with `group_by` and per-currency revenue. — `includes/Services/class-attribution-summary-service.php`
- [X] T024 [P] [US2] `Conversions_Service` (`MAX_PAGE` 100). — `includes/Services/class-conversions-service.php`
- [X] T025 [P] [US2] `Delivery_Health_Service`. — `includes/Services/class-delivery-health-service.php`
- [X] T026 [P] [US1] `Form_Inspection_Service` (codes of FR-041, fixed message templates). — `includes/Services/class-form-inspection-service.php`
- [X] T027 [P] [US1] `Consent_Check_Service`. — `includes/Services/class-consent-check-service.php`
- [X] T028 [P] [US1] `Compatibility_Service`. — `includes/Services/class-compatibility-service.php`

## Phase 9: User Story 4 - Operations catalog (P2)

- [X] T029 [US4] Snapshot test: `Operations::export( Core_Operations::class )` equals the decoded `docs/reference/agent-operations/core.json`; every operation `readonly` true and capability `manage_options`; all ten core operations have an ability name and a CLI path (`clicktrail/run-doctor`, `tracking health`, `attribution summary` among them); ids, ability names and CLI paths unique and well-formed; every `callable` is callable and returns a `Result` whose schema equals the operation's `schema`; the exported form holds no callable and no closure. **Fails on base: class and file absent.** — `tests/unit/OperationsCatalogSnapshotTest.php`
- [X] T055 [US4] Schema-keyword cases in the snapshot test: a recursive walk of every `input_schema` fails on any keyword outside `type`, `properties`, `enum`, `default`, `description`, `format`, and on `format` other than `date`; every bounded numeric property names its bounds in `description`; every `output_schema` uses only `type`, `properties`, `items`, `enum`, `description`; every path on the untrusted-text list of plan.md resolves in its `output_schema` and has a `description` starting with `UNTRUSTED:`; no other `string` property returns stored free text (allow-list of fixed-format properties in the test). — `tests/unit/OperationsCatalogSnapshotTest.php`
- [X] T056 [US4] Provider seam cases: `use_providers()` with a missing class name → catalog built without it, no error; with `Core_Operations` and a double under a test-only class name supplying `plan-repair` → available and absent from `reserved()`; with only `Core_Operations` → `plan-repair`, `run-test`, `apply-repair` reserved and `run()` returns `clicktrail_operation_unavailable`, also when a class named `Repair_Operations` is loadable; the catalog is memoised per provider list (provider `operations()` called once per list); `reset()` restores `PROVIDERS`; source scan: `use_providers(` occurs under `includes/` only in `class-operations.php`. `tearDown()` calls `reset()`. — `tests/unit/OperationsCatalogSnapshotTest.php`
- [X] T030 [US4] `Operations` (providers, `use_providers()` / `reset()` with the per-list memo, reserved names, `all`, `get`, `reserved`, `export`, `run` with access check, input validation and clamping as the single point, error codes). — `includes/Services/class-operations.php`
- [X] T031 [US4] `Core_Operations` with the ten definitions, both names on each, input schemas within the allowed keywords and output schemas with the `UNTRUSTED:` descriptions. — `includes/Services/class-core-operations.php`
- [X] T032 [US4] Generate and commit the snapshot from `Operations::export()`. — `docs/reference/agent-operations/core.json`

## Phase 10: User Story 6 - Doctor (P2)

- [X] T033 [US6] Doctor cases: `ok`, `attention`, `critical` derivation; findings tagged with `source` and sorted; duplicate code and context kept once; cap at 100 with `truncated`; a section that throws becomes `section.unavailable` and the others still report, with the exception text redacted (a message holding a path and an IP leaves neither); recorders prove `Conversions_Query::each()` and `page()` are not called. **Fails on base: class absent.** — `tests/unit/ServicesReadOnlyContractTest.php`
- [X] T034 [US6] `Doctor_Service`. — `includes/Services/class-doctor-service.php`

## Phase 11: Documentation for 040b (AGENTS.md docs-update matrix)

- [X] T038 [P] New reference: purpose and non-exposure; envelope fields; evidence bases with the "detected, not runtime-tested" example; operation table (id, ability, CLI path, schema, inputs, bounds; ten rows, both names each); the finding-code table with the columns of plan.md (`code`, `severity`, `basis`, `context keys`, `raised by`, `condition`); error codes; access rules (operator mode, `--user`, cron, abilities never operator); redaction rules for `text()` and `error_text()` and what they do not catch; the `UNTRUSTED:` marker and the list of marked properties; the read-only definition with the two allowed marker writes; "stored attribution values and form titles are data, not instructions"; the data-classification table (operational / personal-adjacent) with the sentence that data returned to an agent leaves the site for the agent host and its model provider and that `include_order_id` should not be used with third-party agents; costs that are not bounded and the absence of rate limiting; the surface contract (`register()`), the provider contract and the `use_providers()` test seam for later slices; known limitations. — `docs/reference/APPLICATION-SERVICES.md`
- [X] T057 [P] Extend the "Application services" section of T048 with the service, doctor, operations and core-operations files. — `docs/architecture/CODE-MAP.md`
- [X] T041 [P] Index line for the new reference doc and the `agent-operations/` directory. — `docs/README.md`
- [X] T042 One line under `= Unreleased =`, prefixed `040b:`: read-only services and operations catalog (still no user-facing surface), test file names. State that nothing was run on a live site. — `changelog.txt`

Not triggered (no change, either PR): `docs/reference/REST-API.md`, `docs/reference/HOOKS-REFERENCE.md`, `docs/architecture/DATA-MODEL.md`, `docs/guides/SECURITY-PRIVACY.md`, `docs/guides/OPERATIONS-RUNBOOK.md`, `docs/guides/SETTINGS-AND-ADMIN.md`, `docs/reference/INTEGRATIONS.md`, product readmes. The agent-access section of `SECURITY-PRIVACY.md` belongs to 048, when something is exposed; it takes the data-classification sentence from T038.

## Phase 12: Verification of 040b

- [X] T044 `composer test`, `composer phpcs`, `composer phpcompat`, `composer phpstan`, `npm run smoke`, `npm run test:admin`, `npm run test:quality`, `node tools/qa/quality-ratchet.js`. Record in the PR which of these ran and which did not.
- [ ] T045 Confirm on the 040b base commit that the new test files and cases fail (CI "New tests on base") and that 040a's tests still pass unedited.
- [X] T046 `git diff --stat` against the 040b part of plan.md's file list; anything else is reverted or justified in the PR. Confirm no new file except `includes/Services/*` enters the release zip.
- [X] T047 Update the Status line of spec.md with what was actually run (PHPUnit only, or a real WordPress as well) and carry the open questions of plan.md that are still open into the PR description.
- [ ] T058 Tell the owners of 041, 042, 044, 046, 047 and 048 which contract points changed in review (spec.md "Review decisions", last list) and confirm each has taken them before its branch starts.

## Dependencies

Within 040a:

- T001, T002 → everything.
- T003, T004 (green on base, committed) → T012, T013. Never reorder: the pins are the evidence that the extraction changed nothing.
- T005 to T007 → T008 to T010 → T012, T036.
- T011 → T012 → T013 → T014.
- T035 → T036 → T037.
- All 040a code → T048 to T051 → T052, T053.

Within 040b (040a merged):

- T015 to T019 → T020 to T028 (parallel, one file each). T015's catalog data provider needs T030 and T031; write the provider against a literal id list first and switch it to `Operations::all()` in T030.
- `Conflict_Scan` (040a) and T020 to T028 → T034 (doctor).
- T029, T055, T056 → T030, T031 → T032 → T029 green.
- T038 → T054 green.
- All 040b code → T038, T057, T041, T042 → T044 to T047, T058.

## Parallel opportunities

- 040a: after Phase 3, Phase 4 (scan extraction) and Phase 5 (boot seam) touch different files.
- 040b: T020 to T028 are one file each; Phase 9 can proceed beside Phase 8 once T030 has a stub.
- Documentation tasks of one PR are independent of each other.

## Handoff to wave 2

**Branch point**: `main` after **040b** merges. No wave-2 branch starts from 040a alone.

What each slice adds:

- 041 and 042 add only `includes/Abilities/class-registrar.php` / `includes/CLI/class-commands.php` (plus their tests and docs) and iterate `Operations::all()`. 041 gates with `Access::for_current_user()`; 042 with `Access::from_runtime()`.
- 044 adds `includes/Services/class-repair-operations.php` and `docs/reference/agent-operations/repair.json`; no edit to `Operations`.
- 045 writes the four columns named in plan.md; no edit under `includes/Services/`.
- 046 and 047 validate names against `docs/reference/agent-operations/*.json`.
- Provider cases in 041, 042 and 044 use `Operations::use_providers()` and `Operations::reset()`; no test declares a class under `CLICUTCL\Services\Repair_Operations`.

**Merge order** (fixed): 044 → 042 → 041 → 043 → 045 → 046 → 047, then 048.

- 044 goes first so that the catalog every later slice is tested against already holds `plan-repair`, and count assertions in 041 and 042 are checked once against the final catalog. Cases that need "no repair provider" set that up with `use_providers()`, so they hold before and after 044.
- 042 before 041: WP-CLI is the default channel; 041's exposure toggle and docs then refer to commands that exist.
- 043, 045, 046 and 047 follow in the order of what they document or exercise: 046 and 047 name operations and columns that the earlier slices have merged.
- A change to this order is agreed by the owners of the slices that swap places and written into both PR descriptions.

**Rebase rule**: before merge, each slice rebases on current `main`, re-runs its own tests and the full gate list of T044, and records the run in its PR. A slice that was green before the rebase is not merged on that evidence.

**Shared files**:

- `changelog.txt`: each slice appends exactly one line under `= Unreleased =`, starting with its slice number as prefix (`041:`, `042:`, …; this spec uses `040a:` and `040b:`). Nobody edits another slice's line; on conflict, keep both lines in merge order. 048 rewrites the block into release copy.
- `docs/guides/SETTINGS-AND-ADMIN.md` (041, 043, 048) and `docs/guides/OPERATIONS-RUNBOOK.md` (043, 045, 048): each slice adds its own subsection under its own heading and edits no text another slice added; 048 does the final pass after all seven have merged.

## Implementation notes

Written by the implementing engineer, after the code. Where the code and this spec disagreed, the code was followed; every such case is listed here so that 041 to 048 can follow the code.

### What was run

- PHPUnit (stubs in `tests/bootstrap.php`), phpcs, PHPStan, the quality ratchet, `npm run smoke`, `npm run test:admin`, `npm run test:quality`, all green. PHPCompatibility (`composer phpcompat`) could not be run in the build environment (no `composer install`); CI runs it. T044 and T052 are marked done with that exception.
- Nothing was run on a live WordPress site, with a real form builder, WooCommerce, or the Abilities API.
- T045 not done as a separate run: the 040b base is the 040a commit, where none of the 040b classes exists, so `ServicesReadOnlyContractTest`, `OperationsCatalogSnapshotTest` and the operation-wide `ServicesRedactionTest` cases fail there (class not found); CI's "New tests on base" job is the real check. 040a's test files were edited in 040b in two places only, listed below.
- T058 not done: the implementer cannot reach the owners of 041, 042, 044, 046, 047 and 048. The contract points they must take are the "Edits these decisions need in other specs" list in spec.md plus the code changes below (finding codes, `Operations` additions, `JSON_PRESERVE_ZERO_FRACTION`).
- T046 / T053: files outside plan.md's list: `phpstan-baseline.neon` (one entry removed, 59 to 58) and `includes/admin/class-setup-detector.php` (one doc-comment line); both explained below.

### Public API added beyond plan.md (additive)

- `Result`: `schema()`, `data()`, `warnings()`, `is_truncated()`, `sort_findings( int $cap )`, `envelope_schema( string $schema, array $data_schema )`, `iso( ?int $time )`, `assert_json_safe()`. Later slices may use them; none changes the envelope.
- `Conflict_Scan`: `build()`, `input_schema()`, `output_schema()` so the doctor and 044 can treat it like a service. Legacy findings carry a private `_context` key internally; `legacy_report()` and `form_field_findings()` strip it, so the Diagnostics report shape is unchanged.
- `Operations`: `const CONTRACT = 1`; `all()` is keyed by operation id; `export()` derives `provider` from the class name (`Core_Operations` → `core`, `Repair_Operations` → `repair`) and lists only the reserved names that provider set does not supply. Providers implement `public static function operations(): array` (plan.md "Classes").
- Operation definitions accept an optional `input_rules` key (not exported, never in `core.json`): `min` / `max` per integer field, `format` (`date`, `key`) per string field. `Operations::run()` reads it to clamp and validate, since the input schemas may not carry `minimum` / `maximum` / `pattern`. 044's `Repair_Operations` should use the same key for its bounds.
- Every core service is `final class X_Service` with `build( array $input = array(), ?int $now = null ): Result`, `input_schema()` and `output_schema()`; `Operations` reads the schemas from there.

### Finding codes changed to keep one code per condition (FR-041)

The first implementation had two codes for one condition in four places; each was unified on the code the conflict scan already used, and `docs/reference/APPLICATION-SERVICES.md` lists the result:

| plan.md / draft code | code in the implementation | note |
|---|---|---|
| `compat.flyingpress_delay` | `optimizer.flyingpress_delay` | raised by `get-compatibility` and the conflict scan |
| `compat.call_tracking_detected` | `call_tracking.detected` | context `count` in both |
| `forms.capture_disabled` (inspect-form) | `integrations.detected_capture_off` | `inspect-form` passes the builder's platform as `key` |
| `delivery.queue_table_not_ready` | `storage.table_not_ready` with `table: queue` | high when delivery is on, else info |

Other code-level decisions:

- `storage.table_not_ready` for `whatsapp_refs` is low when WhatsApp is on, else info; `events` and `touch_events` are critical; `queue` high when delivery is on, else info.
- `tracking.cookie_scope_fallback` carries `reason` (`ip_or_single_label`, `custom_not_suffix`, `public_suffix`).
- `consent.cmp_source_mismatch` is raised only while consent mode is enabled (a disabled mode raises `consent.disabled_with_cmp_detected` instead), so one site state never carries both. It compares the configured source with the `cmp_source` of every detected CMP, not with `suggested_cmp_source` (review fix): the suggestion is `auto` whenever two sources are detected, so comparing with it flagged every explicit source on a site running a CMP plus the WP Consent API. Context keys are unchanged; `suggested` may be `auto`.
- `get-delivery-health` reports `overdue_seconds: null` and does not raise `delivery.pending_past_retry_interval` while `failed > 0` (review fix). `Queue::get_stats()` takes `oldest_next` over all rows, failed ones included, and FR-023 allows no pending-only query. The envelope shape is unchanged (the field was already nullable); 043 and 044 should not expect the finding on a site with failed rows. `oldest_next_attempt` is still reported as the minimum over all rows, as its schema description says.
- `Redactor::text()` splits a candidate phone run holding more than 15 digits at whitespace and replaces each longest phone-like sequence of parts (review fix): `555-010-9999 555-010-8888` was returned unchanged because the whole run exceeded 15 digits.
- `forms.more_findings` (info, `count`) is added when more than 20 forms need attention; findings are counted before `limit` cuts the form list.
- `get-status` reports the table readiness evidence with `as_of: null` (the readiness markers have no timestamp of their own).
- The doctor marks a section that threw as `unavailable` in `data.sections[]` (plan.md did not name the value) and counts findings before the 100-finding cap.

### Formidable and PHPStan

The Formidable branch of the scan used `method_exists( 'FrmForm', 'get_published_forms' )`, which had a PHPStan baseline entry for the trait path. The moved code uses `is_callable( array( 'FrmForm', 'get_published_forms' ) )` (same behaviour for a static public method) and the baseline entry is removed (59 to 58 entries). The same `is_callable` form is used for WooCommerce's `OrderUtil` in `Compatibility_Service`.

### Trait

`detect_cache_conflict_labels()` stays in the diagnostics trait: `FormPlatformRegistryContractTest` reads it. `form_finding_actions()` and `detect_call_tracking_labels()` were removed after a repository-wide search found no other reference.

### Tests and test doubles

- `wp_get_environment_type()` and `current_time()` are not added to `tests/bootstrap.php`: `tests/helpers/delivery-resilience-doubles.php` declares them unguarded and would fatal. They live, guarded, in `tests/helpers/services-doubles.php`.
- `SurfacesBootTest`'s "no surface class" case runs in a separate process, because other tests in a shared process may declare the surface doubles.
- Data providers run in the parent process, so `ServicesReadOnlyContractTest` and `OperationsCatalogSnapshotTest` list the ten ids literally (`IDS`) instead of reading `Operations::all()` in a provider; a test asserts that the literal list equals the catalog.
- The snapshot test aliases its repair-provider double to `CLICUTCL\Services\Repair_Operations` only when that class is not loadable, so the test keeps working after 044 adds the real class.
- 040a test files edited in 040b: `ServicesResultContractTest::assertValidEnvelope()` now JSON-encodes with `JSON_PRESERVE_ZERO_FRACTION` (an amount of `6.0` otherwise round-trips to the integer `6`; no expectation was weakened), and `ServicesRedactionTest` gained the operation-wide cases of T018.
- Surfaces (041, 042) should encode envelopes with `JSON_PRESERVE_ZERO_FRACTION` for the same reason; the reference doc says so.
- `docs/reference/agent-operations/core.json` was generated from `Operations::export( Core_Operations::class )` with `wp_json_encode( …, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )`; empty `properties` and `default` are written as `{}`. Regenerate it whenever a label, description or schema changes; `OperationsCatalogSnapshotTest` fails otherwise.
- `includes/admin/class-setup-detector.php`: one doc-comment line changed, because it named the removed trait helper `detect_call_tracking_labels()`; no code change.

### QA pass (after 040b)

An independent QA pass checked every FR and SC against the diff and the tests, added `tests/unit/ServicesEdgeCasesTest.php` and fixed four defects. No public method, class name or envelope shape changed; `core.json` is unchanged.

- **Integer input beyond nine digits was rejected, not clamped (FR-021).** `Operations::run()` accepted only digit strings of up to nine digits and integral floats below 1e9, so `per_page: "99999999999"` (WP-CLI passes strings) or `1e12` returned `clicktrail_invalid_input`. Integer input is now an int, an integral finite float, or a digit string with an optional sign and leading zeros; a whole number of any size saturates at `PHP_INT_MAX` / `PHP_INT_MIN` and is then clamped with `input.clamped`. Fractions, `1e3`, hex, empty strings, arrays and booleans are still `clicktrail_invalid_input`. 044 inherits this through `input_rules`.
- **`error_text()` left part of an IPv4-mapped IPv6 address (FR-015).** `::ffff:192.168.0.1` became `[redacted].168.0.1`. A pattern for IPv4-mapped and IPv4-embedded IPv6 literals now runs before the other IPv6 patterns.
- **Invisible format characters survived `Redactor::text()` and `error_text()` (FR-017, SEC-005).** Only the listed bidi and zero-width characters were removed; the Unicode tag block (U+E0000 to U+E007F, used to hide instructions from a human reader), the soft hyphen and invisible operators passed through. Step 2 now removes every character of general category Cf, a superset of the listed ones. The reference doc states the rule.
- **`Status_Service` read the unmasked tracking settings (FR-013).** It called `Tracking\Settings::get()` for the feature flags; it now calls `get_for_admin()`, which carries the same flags. A source-level test forbids the unmasked read in `includes/Services/`.

Checked and left as is (no defect against the spec): an empty site (no option, table marker or conversion) and corrupt stored values (strings, integers or nested arrays in every option and transient a service reads, malformed conversion rows) give a valid envelope from every operation; 2 000 Gravity Forms forms with hostile titles stay inside the `inspect-form` and doctor caps; multisite reads only the current site's options and tables; WordPress without the Abilities API reports `compat.abilities_api_unavailable` as `info`. Observations for later slices: a conversion row whose `created_at` is unreadable (`0000-00-00 00:00:00`) is returned with `created_at: ""`, not an ISO time (the output schema says string; changing it to nullable is a contract change left to a `.v2`); `error_text()` keeps scheme-less host/path text such as `www.example.test/path` and JWT-like runs whose dot-separated segments are shorter than 24 characters, both as FR-015 specifies.

T045 was run by the QA pass: on the 040a commit `7ddb27f` with the 040b test files, `ServicesReadOnlyContractTest` (108 errors), `OperationsCatalogSnapshotTest` (14 errors) and the operation-wide `ServicesRedactionTest` cases fail; on `75d3388` all 040 test files fail except the 22 golden cases of `ConflictScanServiceParityTest`, which pass (SC-001, SC-002).
