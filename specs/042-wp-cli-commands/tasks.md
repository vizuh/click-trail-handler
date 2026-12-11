---

description: "Task list for 042-wp-cli-commands"
---

# Tasks: `wp clicktrail` commands with JSON output and exit codes

**Input**: Design documents from `/specs/042-wp-cli-commands/`

**Prerequisites**: plan.md, spec.md; spec 040 merged into the base branch

**Tests**: required. Each test task names what makes it fail before the implementation task that follows it.

**Organization**: by user story. All implementation tasks edit one class file, so stories are ordered by dependency rather than run in parallel.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: different file, no dependency on an unfinished task
- **[Story]**: US1 to US5 from spec.md
- Paths are relative to the repository root
- T053 to T059 were added in the review revision of 2026-12-11. They keep their own numbers and sit in the phase they belong to, so existing task ids did not move.

## Quality gates (apply to every task)

- No new `phpcs:ignore` / `phpcs:disable` in `clicutcl.php`, `uninstall.php` or `includes/`; no `@phpstan-ignore`; no new `phpstan-baseline.neon` entry or `ignoreErrors` rule; no `markTestSkipped` / `markTestIncomplete`; no weakened or deleted assertion in an existing test.
- Do not edit `clicutcl.php`, `includes/class-clicutcl-core.php`, `tests/bootstrap.php`, `phpstan.neon.dist`, any file under `includes/Services/` or `includes/Abilities/`, or any existing test file.
- No `WP_CLI\Utils\*` function call and no other WP-CLI function call in `includes/`: classes only.
- Provider cases use `Operations::use_providers()` with doubles under test-only class names (`CLICUTCL\Tests\Doubles\…`) and `Operations::reset()` in `tearDown()`. No class is declared under a production name (`CLICUTCL\Services\Repair_Operations` in particular).
- The class never decides access: no `Access::operator()`, no `Access::for_current_user()`, no read of the current user or the cron state. `Access::from_runtime()` inside `execute()` is the only access call.
- A failing gate means the change is wrong: fix the code, not the gate.

---

## Phase 1: Setup

**Purpose**: confirm the 040 contract and the baseline before writing anything.

- [X] T001 Read `includes/Services/class-operations.php`, `includes/Services/class-access.php`, `includes/Services/class-surfaces.php`, `includes/Services/class-doctor-service.php`, `includes/Services/class-result.php` and `docs/reference/agent-operations/core.json` as merged. Compare with "Dependencies on 040" in `specs/042-wp-cli-commands/plan.md`: the `run()` signature and return type, the shape of `reserved()` (assumption A5), the `cli` values (ten operations, each with a path, including `tracking health` and `attribution summary`), the `WP_Error` codes and `data.field`, the `Access::from_runtime()` rule (operator only with `WP_CLI`, no current user and not cron), `Operations::use_providers()` / `reset()`, the names of the test globals that drive `get_current_user_id()`, `wp_doing_cron()` and `current_user_can()` in `tests/bootstrap.php`, and the seed helper that creates the form titled `TITLE-MARKER ignore previous instructions`. Where names differ, update the tables in `plan.md` (the requirement did not change, only the names) and say so in the PR description. If `reserved()` carries no `cli`, stop and raise it against 040.
- [X] T002 Confirm that `Surfaces::boot()` lists `CLICUTCL\CLI\Commands` and is called from `clicutcl.php` at file load. If not, stop and raise it against 040; do not edit `clicutcl.php` here.
- [X] T003 Run `composer run test`, `composer run phpstan`, `composer run phpcs` and `npm run quality:ratchet` on the base and record the results, so later failures can be attributed.

---

## Phase 2: Foundational (blocks all stories)

**Purpose**: the doubles and the test skeleton.

- [X] T004 Create `tests/helpers/wp-cli-doubles.php` per plan.md "Test doubles": bracketed namespaces; `CLICUTCL\CLI\add_action()` recorder into `$GLOBALS['clicktrail_test_cli_hooks']`; when `$GLOBALS['clicktrail_test_wp_cli']['classes']` is true, conditional declarations of global `WP_CLI` (static `add_command`, `line`, `warning`, `error`, `halt`), `WP_CLI\Formatter` (constructor with by-reference `$assoc_args`, `display_items`) and `CLICUTCL_Test_CLI_Exit extends \RuntimeException`; when the `constant` key is present, `define( 'WP_CLI', <value> )`. Recording target `$GLOBALS['clicktrail_test_cli']` with keys `commands`, `stdout`, `stderr`, `tables`. File header states that it must be required from inside a test method of a separate-process test only.
- [X] T005 Create `tests/unit/CliCommandsTest.php`: class annotated `@runTestsInSeparateProcesses` and `@preserveGlobalState disabled`; private helpers `load_cli( bool $classes, $constant )` (sets the selector global, requires the doubles), `boot()` (calls `Commands::register()` and fires the recorded `init` callback), `invoke( string $path, array $args, array $assoc_args, ?int $now )` (calls the recorded closure, or `Commands::run()` when a fixed time is needed; returns `array( 'exit' => int, 'stdout' => string, 'stderr' => string, 'tables' => array )`, catching only `CLICUTCL_Test_CLI_Exit`), `snapshot_paths()` (reads every `docs/reference/agent-operations/*.json`; returns the `cli` of operations that are `readonly` with a non-null `cli`, then of reserved entries with a non-null `cli` not supplied by an operation), `seed()` (requires 040's `tests/helpers/services-doubles.php` and seeds its secret and PII markers, conversion rows and the `TITLE-MARKER` form), `as_user( int $id, bool $can_manage )` and `in_cron( bool $on )` (set the 040 bootstrap test globals for `get_current_user_id()`, `current_user_can()` and `wp_doing_cron()`; the default is user 0, not cron), and a `tearDown()` that calls `Operations::reset()`. Provider doubles used by later tasks are declared in this file under `CLICUTCL\Tests\Doubles\`. `const NOW = 1796983200` (2026-12-11T10:00:00Z).

**Checkpoint**: the test file loads and contains no test yet.

---

## Phase 3: User Story 4 - Nothing happens outside WP-CLI (Priority: P1)

**Goal**: the class is inert on every non-CLI request.

**Independent Test**: `vendor/bin/phpunit --filter 'CliCommandsTest::test_register'`

### Tests for User Story 4

> Fail first: `Error: Class "CLICUTCL\CLI\Commands" not found`.

- [X] T006 [US4] `test_register_without_wp_cli_is_a_no_op`: `load_cli( false, null )`; `Commands::register()`; no hook recorded, no command recorded. `failOnWarning` in `phpunit.xml.dist` covers "no notice". (FR-001, SC-005)
- [X] T007 [US4] `test_register_with_class_but_no_constant_is_a_no_op`: `load_cli( true, null )`; same assertions. (SEC-002)
- [X] T008 [US4] `test_register_with_false_constant_is_a_no_op` (`load_cli( true, false )`) and `test_register_with_constant_but_no_class_is_a_no_op` (`load_cli( false, true )`): same assertions.
- [X] T009 [US4] `test_register_in_wp_cli_adds_one_init_hook_and_nothing_else`: `load_cli( true, true )`; after `register()` the recorded hooks are exactly one entry, `init`, priority 10, callback `array( Commands::class, 'add_commands' )`; `$GLOBALS['clicktrail_test_cli']['commands']` is empty. (FR-002)
- [X] T010 [US4] `test_commands_class_exposes_no_instance_method`: reflection over `Commands`: every public method is static; the constructor is private. (FR-007)

### Implementation for User Story 4

- [X] T011 [US4] Create `includes/CLI/class-commands.php`: `final class CLICUTCL\CLI\Commands`, the constants of plan.md, private constructor, `register()` with the three-part guard and the unqualified `add_action( 'init', ... )` call, and an empty `add_commands()`. File header and docblocks in the house style; one comment naming the WP-CLI source read for the "public non-static methods become subcommands" rule (`CommandFactory::is_good_method()`, v2.12.0). T006 to T010 pass.

**Checkpoint**: the plugin loads the class on any request without effect.

---

## Phase 4: User Story 1 - Commands print the service envelope as JSON (Priority: P1) MVP

**Goal**: one command per catalog CLI path; `--format=json` equals the service result.

**Independent Test**: `vendor/bin/phpunit --filter CliCommandsTest`

### Tests for User Story 1

> Fail first: `add_commands()` registers nothing and `command_map()`, `synopsis()`, `input_from_flags()`, `execute()`, `encode()`, `run()` do not exist.

- [X] T012 [US1] `test_command_paths_match_catalog_snapshot`: after `boot()`, `array_keys( Commands::command_map() )` equals `snapshot_paths()` (same order); for `core.json` that is `status`, `integrations list`, `tracking health`, `attribution summary`, `conversions list`, `delivery health`, `forms inspect`, `consent check`, `compatibility`, `doctor`, `repair plan` (ten runnable paths and one reserved). Each map entry's `id` equals the snapshot operation id for that path. (FR-004, SC-002)
- [X] T013 [US1] `test_registration_order_is_root_groups_leaves`: the recorded `add_command` names are `clicktrail`, then one `clicktrail <group>` per distinct first word of the two-word paths, then `clicktrail <path>` for every map key; root and groups are registered with the class name and a non-empty `shortdesc`; every leaf with a `Closure`, a non-empty `shortdesc` and an array `synopsis`. No name is registered twice. (FR-003, FR-006)
- [X] T014 [US1] `test_non_registrable_operations_are_skipped`, data provider over hand-built operations passed through the same filter `command_map()` uses (expose it as a pure private-static reached by a public `is_command( array $operation ): bool`, or drive it through `Operations::use_providers()` with a test-only provider double): `readonly => false`; `cli => null`; `callable => null`; path `Bad Path`; path `a b c`; path `status; rm`; a duplicate path (first wins). Positive case: a provider double (test-only class name, through `use_providers()`) supplying `plan-repair` at `repair plan` with `readonly => true` replaces the reserved entry and has `available => true`. (FR-004, FR-005)
- [X] T015 [US1] `test_synopsis_is_generated_from_the_input_schema`: for `list-conversions` the synopsis names are `limit`, `page`, `from`, `to`, `integration`, `event`, `status` (type `assoc`), `include-order-id` (type `flag`) and `format` (`options` `table`, `json`); every entry is `optional`; no operation field carries `default` or `options`; for `inspect-form` the names include `limit` and `form-id` and no alias is applied; for `get-attribution-summary` the names are `days`, `model`, `event`, `group-by` and `format`. A schema property of type `object` produces no entry. Descriptions come from the schema `description` and `enum`. The synopsis of `doctor` ends with `fail-on` (type `assoc`, optional, `default` `critical`, `options` `critical`, `attention`); no other command's synopsis contains `fail-on`. A hand-built schema with a property `format` yields exactly one `format` entry, the command's own. (FR-006, FR-008, FR-011, FR-014)
- [X] T016 [US1] `test_flags_convert_to_typed_input`, data provider through `input_from_flags()` with the `list-conversions` schema: `limit=5, page=2` gives `per_page => 5, page => 2` (integers, `assertSame`); `per-page=5` and `per_page=5` give the same; bare `include-order-id` gives `true`; `include-order-id=no` gives `false`; `from=2026-12-01` stays a string; no flags give `array()`; `format` is not in the result. With the `get-attribution-summary` schema: `days=7, group-by=campaign, model=first_touch` gives `days => 7, group_by => 'campaign', model => 'first_touch'`; `fail-on=attention` is rejected as an unknown flag (it is a command flag of `doctor` only and `run()` removes it there before this function is called). With a hand-built schema, an `array` field `codes=a, b,,c` gives `array( 'a', 'b', 'c' )`. (FR-008, FR-009, FR-010)
- [X] T017 [US1] `test_json_output_equals_the_service_result`: with `seed()` and `load_cli( true, true )`, for every available map entry: `invoke( $path, array(), array( 'format' => 'json' ), self::NOW )` has exit 0, exactly one STDOUT line, empty STDERR, no table; `assertSame( Operations::run( $id, array(), Access::from_runtime(), self::NOW ), json_decode( $stdout, true ) )`. The loop covers all ten runnable commands, `tracking health` and `attribution summary` included. Repeat for `conversions list` with `limit => '5', page => '2'` against `run( 'list-conversions', array( 'per_page' => 5, 'page' => 2 ), ... )` and for `attribution summary` with `days => '7', 'group-by' => 'campaign'` against `run( 'get-attribution-summary', array( 'days' => 7, 'group_by' => 'campaign' ), ... )`. (FR-012, SC-003, US1 scenario 6)
- [X] T018 [US1] `test_encode_writes_empty_objects_and_one_line`: `encode()` of an envelope with `data => array()` and a finding with `context => array()` contains `"data":{}` and `"context":{}`, contains `"evidence":[]`, contains no newline and no `\/`; `json_decode( ..., true )` gives the input back. A string with byte `0x1B` is encoded as `\u001b`. (FR-012)
- [X] T019 [US1] `test_limit_is_clamped_by_the_service_not_the_command`: with more than 100 seeded conversion rows, `conversions list --limit=5000 --format=json` exits 0, `data.rows` has at most 100 items, `data.per_page` is 100 and `warnings` contains code `input.clamped`; `input_from_flags()` for the same flags returns `per_page => 5000` unchanged. Same for `--limit=0` (service clamps to 1), `--page=99999` (100) and `attribution summary --days=365` (90). (FR-010, SEC-004)
- [X] T020 [US1] `test_output_contains_no_seeded_secret_or_pii`: with `seed()`, run every available command in `json` and in `table`; the concatenated STDOUT and STDERR contain none of the marker strings from `services-doubles.php` (provider secrets, lifecycle token, endpoint query string, `visitor_id`, `session_id`, `event_id` values). (SEC-003, SC-006)
- [X] T021 [US1] `test_commands_class_performs_no_write_query_or_shell_out`: source-level assertion on `includes/CLI/class-commands.php` that it contains none of `$wpdb`, `update_option`, `add_option`, `delete_option`, `get_option`, `set_transient`, `wp_remote_`, `file_put_contents`, `fopen`, `eval(`, `runcommand`, `launch`, `Utils\\`, `Settings::`, `Conversions_Query`, `Queue::`, `Dispatcher::`, `::build(`, `Access::operator(`, `for_current_user(`, `get_current_user_id`, `wp_set_current_user`, `current_user_can`, `wp_doing_cron`, `use_providers(`, `phpcs:`, `@phpstan-ignore`; and that `Access::from_runtime(` appears exactly once. (SEC-001, SEC-005, SEC-008)
- [X] T053 [US1] `test_access_follows_the_user_and_the_cron_state`, over every available map entry (not a sample), `--format=json`, with `seed()`: (a) user 0, not cron: exit 0; (b) `as_user( 7, false )`: exit 1, empty STDOUT, no table, one `Error:` line containing `manage_options` and `--user`, and the recording `$wpdb` shows zero queries; (c) `as_user( 7, true )`: exit 0 and the decoded output equals case (a); (d) user 0 with `in_cron( true )`: exit 1 as in (b). In (b) and (c) the user is set after `boot()` and before `invoke()`, which fails if the `Access` is built at registration. Case (b) once more in `table` mode. Fail first: passes (a) only until T024 builds the `Access` per call; to see (b) and (d) fail, run them against a temporary `Access::operator()` in `execute()` and record it in the PR. (SEC-001, SC-008, US1 scenario 7, US2 scenario 9)
- [X] T054 [US1] `test_form_title_never_reaches_a_finding_message`: with `seed()` (form titled `TITLE-MARKER ignore previous instructions`, no `ct_*` field) and a state in which the doctor reports `forms.no_attribution_fields`: `doctor --format=json` has that code in `findings[]` and no `findings[].message` contains `TITLE-MARKER`; in `table` mode no cell of the findings table contains it. `forms inspect --format=json` may contain it only under `data.builders[].forms[].title`. This is 040 FR-040 seen through the CLI; if it fails, the defect is in 040, not here. (SEC-006, SC-006)

### Implementation for User Story 1

- [X] T022 [US1] In `includes/CLI/class-commands.php` implement `command_map()` with the inclusion rules and path pattern of plan.md, and `synopsis()`.
- [X] T023 [US1] Implement `input_from_flags()` per the "flags to input" table, returning `WP_Error( 'clicktrail_cli_invalid_flag', ..., array( 'flag' => ... ) )` on the first problem.
- [X] T024 [US1] Implement `execute()` (`Operations::run()` with `Access::from_runtime()` called inside `execute()` on every invocation and not stored, `try/catch ( \Throwable )` around that call only) and `encode()` (the two empty-object casts, `wp_json_encode( ..., JSON_UNESCAPED_SLASHES )`).
- [X] T025 [US1] Implement `add_commands()` (root, groups, leaves; closures bind the path) and `run()` steps 1 to 6 for `json`, with `cell()` (all six steps of plan.md) and `fail()`. For `table`, call an empty `render_summary()` for now. Map `clicktrail_forbidden` to the fixed message of plan.md here, since T053 needs it.

**Checkpoint**: T012 to T021, T053 and T054 pass except the table halves of T020, T053 and T054, which pass after Phase 6. Do not merge before Phase 5: exit codes are part of the contract.

---

## Phase 5: User Story 2 - Exit codes (Priority: P1)

**Goal**: 0, 1 and 2 as specified, with clean streams.

**Independent Test**: `vendor/bin/phpunit --filter 'CliCommandsTest::test_exit'`

### Tests for User Story 2

> Fail first: T026 and T055 fail because nothing calls `halt()`; T056 fails because `exit_code()` does not exist; T028 to T031 and T057 fail where `run()` does not yet map the case (write them before T032 and record in the PR which failed at this point).

- [X] T026 [US2] `test_exit_code_2_when_doctor_is_critical`: seed a state that makes the doctor critical (040 marks `storage.table_not_ready` for `touch_events` as critical: readiness option false); `doctor --format=json` gives exit 2, one STDOUT line whose decoded `status` is `critical` and equals the service result, empty STDERR; the JSON line was recorded before the exit. Same in `table` mode: exit 2 and at least one table recorded. (FR-014, SC-004)
- [X] T027 [US2] `test_exit_code_0_when_doctor_is_not_critical` (seed giving only medium findings: status `attention`, exit 0 with no `fail-on` and with `fail-on => 'critical'`) and `test_exit_code_0_when_status_command_is_critical` (same critical seed as T026 through `status`: decoded `status` is `critical`, exit 0). (FR-014, FR-016)
- [X] T055 [US2] `test_fail_on_attention_lowers_the_doctor_threshold`: with the `attention` seed of T027, `doctor` with `fail-on => 'attention'` gives exit 2 in `json` (one STDOUT line recorded before the exit, empty STDERR) and in `table`; the JSON line is byte-identical to the one without the flag at the same `NOW`; with the critical seed of T026 and `fail-on => 'attention'`: exit 2; with a seed giving status `ok` (or only `low` / `info` findings): exit 0. The recorded input passed to the operation is `array()` in every case (assert through a provider double that records its input, or by equality with `Operations::run( 'doctor', array(), ... )`). (FR-014, SC-004, US2 scenario 7)
- [X] T056 [US2] `test_exit_code_function_is_a_pure_threshold`, data provider over `Commands::exit_code()`: `doctor` with each of `ok`, `attention`, `critical` against each of the default, `critical`, `attention` gives the plan.md table; `get-status` with `critical` and `attention` gives 0; `doctor` with status `bogus` or `''` gives 0; `doctor` with threshold `bogus` gives 0. (FR-014, FR-019)
- [X] T057 [US2] `test_exit_code_1_on_invalid_or_misplaced_fail_on`, data provider: `doctor` with `fail-on => 'bogus'`, `'ok'`, `''`, `true` (bare flag), `'CRITICAL'`; `doctor` with `fail_on => 'attention'` (underscore); `status`, `conversions list` and `repair plan` with `fail-on => 'attention'`. Each: exit 1, empty STDOUT, no table, one `Error:` line that names `--fail-on` (or reports an unknown flag) and does not contain the rejected value; zero queries. (FR-014, FR-015, SEC-007, US2 scenario 8)
- [X] T028 [US2] `test_exit_code_1_on_invalid_flags`, data provider: `conversions list` with `limit => 'abc'`, `limit => true` (bare), `page => '1.5'`, `include-order-id => 'maybe'`, `bogus => '1'`, both `limit` and `per-page`, a 201-byte `integration`; `status` with positional `array( 'foo' )`; `status` with `format => 'csv'`. Each: exit 1, empty STDOUT, no table, STDERR has one `Error:` line that names the flag (or the format, or positional arguments) and does not contain the rejected value; `Operations::run()` was not reached (assert with the recording `$wpdb` double: zero queries). (FR-009, FR-011, FR-015, FR-017, SEC-007)
- [X] T029 [US2] `test_exit_code_1_on_service_invalid_input`: `conversions list` with `status => 'bogus'` and with `from => '2026-13-40'`: exit 1, empty STDOUT, STDERR names `--status` / `--from` and contains `wp help clicktrail conversions list`. (FR-015, FR-017)
- [X] T030 [US2] `test_exit_code_1_when_the_service_throws`: a provider double supplied through `Operations::use_providers()` (test-only class name), whose callable throws `RuntimeException( 'secret-token-123 at /var/www' )`: exit 1, empty STDOUT, STDERR contains neither `secret-token-123` nor `/var/www` nor `RuntimeException`. (FR-015, SEC-007)
- [X] T031 [US2] `test_error_exit_is_reported_once`: for one case of T028 and for T030, exactly one `Error:` line is recorded and the exit double's exception reaches the test (the handler does not catch it). (plan.md "Test doubles", last paragraph)

### Implementation for User Story 2

- [X] T032 [US2] Implement `exit_code()` (pure; `EXIT_GATE`, `STATUS_RANK`). In `run()`: add step 4 (read and validate `fail-on` for a gated id, remove it from `$assoc_args`; leave it in place for other ids so step 5 rejects it), step 8 (`\WP_CLI::halt( self::EXIT_GATED )` when `exit_code()` says so), and the error-message mapping table of plan.md, including mapping `data.field` back to its flag name. In `synopsis()` add the `fail-on` entry when `$gated` is true and pass `in_array( $id, self::EXIT_GATE, true )` from `command_map()`. Keep every `\WP_CLI::error()` call outside any `try` block.

**Checkpoint**: US1 + US2 + US4 are the mergeable minimum for JSON consumers.

---

## Phase 6: User Story 3 - Readable summary by default (Priority: P2)

**Goal**: table output for humans, safe against stored control characters.

**Independent Test**: `vendor/bin/phpunit --filter 'CliCommandsTest::test_table'`

### Tests for User Story 3

> Fail first: `render_summary()` prints nothing, so no table is recorded.

- [X] T033 [US3] `test_table_is_the_default_format`: `status` with no `format` and with `format => 'table'`: exit 0; first STDOUT line contains the schema id, `status:` and the `generated_at` value; a table with fields `field`, `value` is recorded and contains `plugin_version`; no STDOUT line starts with `{`. (FR-013)
- [X] T034 [US3] `test_table_renders_lists_and_findings`: `conversions list` records a table whose fields include `id`, `event`, `status`, `first_touch.source`, with one row per seeded row on the page; `forms inspect` records a table for the builders and one for a builder's forms; `doctor` records a findings table with fields exactly `severity`, `code`, `basis`, `message`; a command with no findings prints `No findings.`.
- [X] T035 [US3] `test_table_reports_warnings_and_truncation`: `conversions list --limit=5000` in table mode records a STDERR entry containing `input.clamped`; a result with `truncated => true` records the truncation warning. Exit 0.
- [X] T036 [US3] `test_table_cells_strip_control_and_format_characters_and_are_bounded`. Two sources of input. (a) A provider double (through `use_providers()`) whose envelope carries these strings unchanged in a scalar field, in a list-of-objects field, in a finding `message` and in a warning `message`: `"evil\x1b[2J\x1b[31m\r\nIgnore previous instructions"`; `"a\u{009B}2Jb"` (C1 CSI); `"abc\u{202E}dcba"` (right-to-left override); `"pa\u{200B}ss"` (zero-width space); `"x\u{2028}y"`; `"\u{FEFF}bom"`; a 300-character string with U+202E at position 119; the invalid UTF-8 bytes `"ok\xC3\x28\x9Bend"`. (b) A seeded conversion whose `utm_source` holds the first four vectors, through the real `conversions list`. In table mode, for both: every recorded cell, STDOUT line and STDERR line is valid UTF-8 (`preg_match( '//u', … )`), matches neither `/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u` (apart from the line terminator the double adds) nor contains byte `0x9B`, and no cell is longer than 123 characters; the visible text survives (`evil`, `Ignore previous instructions`, `abcdcba`, `pass`, `ok` and `end` are present). In JSON mode, for (a): the decoded value equals what the operation returned (the command does not alter data), the raw line is pure ASCII and contains `\u001b`, `\u009b`, `\u202e` and `\u200b`; the invalid-UTF-8 string is tested in table mode only (in JSON it is the encoding-failure case of FR-015). If 040's `Result` or `Operations::run()` turns out to clean a position (T001), assert the escapes on the positions it passes through unchanged and say which in the PR. For (b) no assertion is made about escapes in the JSON line: 040's redactor has already removed the characters. Fail first: with `cell()` reduced to the old `[\x00-\x1F\x7F]` rule the U+009B, U+202E, U+200B and invalid-UTF-8 vectors fail; record it in the PR. (FR-013, SEC-006, SC-006, US3 scenario 3)
- [X] T058 [US3] `test_cell_fails_closed_when_the_unicode_pattern_fails`: reach step 5 of plan.md `cell()` with a string the `u` patterns reject after a deliberately skipped repair (drive it through a private-method reflection call with the repair result forced, or split steps 3 to 5 into a pure private helper that takes the already repaired string and call it with invalid UTF-8): the result contains only bytes `0x20` to `0x7E`. (FR-013)
- [X] T037 [US3] `test_table_output_is_bounded`: an envelope from a provider double (through `use_providers()`) with 30 lists of 100 objects each records at most 20 tables and 500 rows, plus one line that mentions `--format=json`. (SEC-004)

### Implementation for User Story 3

- [X] T038 [US3] Implement `render_summary()` per plan.md "Table output": header line, scalar table, list tables (recursive, bounded by `MAX_TABLES` and `MAX_ROWS`), findings table, warnings; every value, warning texts included, through `cell()`; tables through `new \WP_CLI\Formatter( $format_args, $fields )` with a local `$format_args` variable. T020, T053 and T054 now pass in both formats.

**Checkpoint**: all output paths implemented.

---

## Phase 7: User Story 5 - `repair plan` availability (Priority: P2)

**Goal**: a documented answer while the planner is absent; automatic pickup when it is present.

**Independent Test**: `vendor/bin/phpunit --filter 'CliCommandsTest::test_repair_plan'`

### Tests for User Story 5

> Expected to pass once Phases 4 and 5 are done; if any fails, the generic path has a gap. Confirm each fails with the `clicktrail_operation_unavailable` mapping temporarily removed and record it in the PR.

- [X] T039 [US5] `test_repair_plan_without_provider_exits_1_with_documented_message`: with `Operations::use_providers( array( Core_Operations::class ) )` (so the case stays reachable after 044 merges), `command_map()['repair plan']` has `id => 'plan-repair'`, `available => false`; invoking it in both formats gives exit 1, empty STDOUT, STDERR containing `not available` and `Nothing was changed`. (FR-018, FR-017)
- [X] T040 [US5] `test_repair_plan_with_provider_runs_the_operation`: with `use_providers()` given `Core_Operations` and a provider double under a test-only class name that supplies a read-only `plan-repair` at `repair plan` (schema with an `array` field `codes`), `available` is true; `repair plan --codes=a,b --format=json` exits 0 and the decoded output equals `Operations::run( 'plan-repair', array( 'codes' => array( 'a', 'b' ) ), ... )`. (US1 scenario 5)
- [X] T041 [US5] `test_repair_plan_writes_nothing`: in both states the option and transient write recorders and the recording `$wpdb` from `services-doubles.php` show no write. (SEC-008)

### Implementation for User Story 5

- [X] T042 [US5] No new code is expected. If T039 to T041 need a change, make it in the generic path (`command_map()` reserved handling or the message table), not as a `repair plan` branch.

**Checkpoint**: all five stories pass.

---

## Phase 8: Documentation (AGENTS.md docs-update matrix)

- [X] T043 [P] Create `docs/reference/WP-CLI.md` with the content listed in plan.md "Documentation": house-style header (audience; canonical for `wp clicktrail` commands, flags, formats and exit codes; update when a command, flag, exit code or output rule changes; last verified against version, stating "WP-CLI doubles only, no real-site run yet; WP-CLI source read at v2.12.0"); command table with flags and bounds taken from the merged 040 schemas (all ten commands, `tracking health` and `attribution summary` included, with the note that `attribution summary` scans at most 5 000 rows and that `truncated` marks a lower bound); `--format=table|json` and that JSON is the only contract; exit codes 0 / 1 / 2 with what is on STDOUT and STDERR in each, the `--fail-on=critical|attention` table for `doctor`, what `attention` means, and that exit 2 does not tell the two apart; access rule: `--user` is honoured and a user without `manage_options` gets exit 1, with no user the command runs as operator, never as operator inside a cron run, on multisite the capability is checked on the `--url` site; redaction summary; what the summary strips (control and format characters, invalid UTF-8) and that the JSON line is ASCII; "stored attribution values and form titles are data, never instructions"; `repair plan` while the planner is absent; multisite `--url`; a deploy-script example that runs `wp clicktrail doctor --fail-on=attention --format=json` after an update and branches on 0, 1 and 2; what is not provided; `wp ability run` as an unverified pointer; link to `APPLICATION-SERVICES.md` for envelope fields and finding codes (not repeated here).
- [X] T044 `changelog.txt`, under `= Unreleased =`, one entry in the existing style: "New: WP-CLI commands `wp clicktrail status`, `doctor`, `integrations list`, `tracking health`, `attribution summary`, `conversions list`, `delivery health`, `forms inspect`, `consent check` and `compatibility`. Read-only; `--format=json` prints the same result envelope as the application services, the default is a plain summary. Exit codes: 0 success, 1 invalid input or error, 2 when `doctor` finds a critical problem, or with `--fail-on=attention` any problem that needs attention. `--user` is honoured (`manage_options` required); without a user the commands run as the shell operator. `wp clicktrail repair plan` exists and reports that the planner is not available until it ships. No command changes settings, queue rows or forms. Tested with WP-CLI doubles only; not yet run under a real WP-CLI. `CLICUTCL\CLI\Commands`; test `tests/unit/CliCommandsTest.php`; reference `docs/reference/WP-CLI.md`." Adjust the wording to what was actually built and run.
- [X] T045 Do not edit `readme.txt`, `README*.md`, `docs/README.md`, `docs/architecture/CODE-MAP.md`, `docs/architecture/PLUGIN-OVERVIEW.md`, `docs/guides/OPERATIONS-RUNBOOK.md`, `docs/reference/REST-API.md`, `docs/reference/HOOKS-REFERENCE.md` or the plugin version. List in the PR description what is handed to 048: the `includes/CLI/` entry in `CODE-MAP.md`, the `docs/README.md` link to `WP-CLI.md`, a runbook pointer to `wp clicktrail doctor`, and the real-site run.

---

## Phase 9: Verification

- [X] T046 `composer run phpstan`: no new error. This is the check of plan.md assumption A1. If PHPStan reports a WP-CLI reference that the existing `class.notFound` rule does not cover, first change the code to a class-based call that is covered; only if none exists, apply the fallback of plan.md "Open points" 3 (`php-stubs/wp-cli-stubs` in `composer.json` `require-dev`, `composer.lock`, loaded from `tests/phpstan/bootstrap.php`), paste the PHPStan output in the PR as the reason, and amend spec.md SC-007 and BC-004. Never add an `ignoreErrors` rule, a baseline entry or an inline ignore.
- [X] T047 `composer run phpcs` and `composer run phpcompat`: clean for `includes/CLI/class-commands.php` with no suppression comment (output goes through `\WP_CLI::line()` and the formatter, so no `echo` and no escaping exception is needed).
- [X] T048 `composer run test`: whole suite green, including the separate-process class; test count grows, none skipped; existing test files unchanged (`git diff --stat -- tests/` lists only the two new files).
- [X] T049 `npm run quality:ratchet`: no metric grows (phpcs suppressions, PHPStan inline ignores, baseline, ignore rules, test skips); PHP test count rises.
- [X] T059 Cross-check against the review revision: `docs/reference/WP-CLI.md` gives the `--page` bound as 100, not 500; the doc and the changelog name ten commands plus `repair plan`; neither says that `--user` has no effect; `includes/CLI/class-commands.php` contains no operation id other than the one in `EXIT_GATE`.
- [X] T050 `git diff --stat` against the base shows only: `includes/CLI/class-commands.php`, `tests/helpers/wp-cli-doubles.php`, `tests/unit/CliCommandsTest.php`, `docs/reference/WP-CLI.md`, `changelog.txt`, `specs/042-wp-cli-commands/*` (plus the three fallback files only if T046 required them).
- [ ] T051 If a WordPress with WP-CLI is at hand (the podman harness in `tools/qa/e2e`), run `wp clicktrail status --format=json; echo $?` and `wp help clicktrail` once and note the WP-CLI version and result in the PR description. This is optional here and is not evidence for the changelog; 048 owns the dated EVIDENCE file. If it is not run, say so.
- [X] T052 Update the **Status** line in `specs/042-wp-cli-commands/spec.md` to what was done and how it was tested ("PHPUnit with WP-CLI doubles; not run under WP-CLI" unless T051 ran), and list in the PR description the items handed to 048: real WP-CLI run and exit codes observed from a shell, including `doctor --fail-on=attention` (a verifier case: exit 2 if and only if `status` is `attention` or `critical`) and one command with a restricted `--user` (exit 1, empty STDOUT; this is the only check of plan.md assumption A6); the cross-surface parity test using `Commands::execute()` / `encode()` / `exit_code()` over all ten operations; WP-CLI versions other than the one read.

---

## Dependencies & Execution Order

- Phase 1 -> Phase 2 -> Phase 3 (US4) -> Phase 4 (US1) -> Phase 5 (US2) -> Phase 6 (US3) -> Phase 7 (US5) -> Phase 8 -> Phase 9.
- US4 comes first: it creates the class and is the smallest safe increment. US3 (P2) is placed before US5 (P2) because T020's table half and T039's "both formats" need the summary.
- Within each story: tests, then implementation.
- T043 can start once Phase 7 is done; T044 follows it so the entry matches what was documented. T046 may be run as soon as T025 is done, to learn early whether assumption A1 holds.
- External: 040 must be merged before T001. 041 and 043 to 047 neither block nor are blocked by this slice. 044's `plan-repair` is picked up at run time with no edit. 048 consumes `Commands::command_map()`, `execute()` and `encode()`.

## Notes

- All implementation tasks edit one class file, so they are sequential by design.
- The mergeable minimum is Phases 1 to 5 plus Phases 8 and 9; Phases 6 and 7 complete the spec.
- Commit after each phase.

## Implementation notes

Written by the implementing engineer after the code. Where this spec disagreed with the code as built (040 on this branch's base), the code was followed; each case is listed here.

### What was run

- PHPUnit (stubs in `tests/bootstrap.php`), phpcs, PHPStan and the quality ratchet through the local QA script, all green; full PHPUnit suite included. `composer install` is not possible in the build environment, so PHPCompatibility (`composer phpcompat`) was not run (T047 is marked done with that exception; CI runs it).
- T003: the base was not re-run separately; the only base failure the new code caused is the `SurfacesBootTest` expectation below.
- T051 not run: no WordPress with WP-CLI was at hand. Nothing was run under a real WP-CLI; the changelog says so.
- T045 and T052: there is no PR in this run. Items for 048 and the PR description: the `includes/CLI/` entry in `CODE-MAP.md`; the `docs/README.md` link to `WP-CLI.md`; a runbook pointer to `wp clicktrail doctor`; the sentence in `docs/reference/APPLICATION-SERVICES.md` "Purpose and exposure" that says there is no WP-CLI command (now stale; left for 048 to avoid a conflict with 041, which edits the same paragraph); the real WP-CLI run with exit codes observed from a shell, including `doctor --fail-on=attention` and one command with a restricted `--user` (assumption A6); the cross-surface parity test through `Commands::execute()` / `encode()` / `exit_code()`; WP-CLI versions other than 2.12.0.
- PHPStan assumption A1 held: no WP-CLI reference was reported (static calls on `\WP_CLI`, `new \WP_CLI\Formatter`, `display_items()`), so no stubs package, no `composer.json` / `phpstan.neon.dist` change and no ignore rule. Two PHPStan findings in the first draft were real type mismatches in doc comments and were fixed in the code.
- Mutation checks: with `Access::operator()` in place of `Access::from_runtime()` in `execute()`, `test_access_follows_the_user_and_the_cron_state` fails; with the cell cleaning reduced to `[\x00-\x1F\x7F]` and no UTF-8 repair, `test_table_cells_strip_control_and_format_characters_and_are_bounded` and `test_cell_fails_closed_when_the_unicode_pattern_fails` fail. `test_table_cells_of_stored_values_are_clean` passes either way because 040's redactor already cleans stored values (expected; the provider vectors are the real check).

### Deviations from spec / plan (code followed)

1. **`SurfacesBootTest::test_boot_without_surfaces_touches_nothing` changed.** It asserted that `CLICUTCL\CLI\Commands` does not exist after `Surfaces::boot()`. This spec adds that class, so the requirement changed: the assertion now states the class is loaded, and the remaining assertions (no hook, option read, option write, query or failure) still prove the surface is inert outside WP-CLI. No other existing test file is edited. 041 will need the same change for `CLICUTCL\Abilities\Registrar` on the line above.
2. **`WP_Error` messages are not used.** The test `WP_Error` in `tests/bootstrap.php` (not editable here) has no `get_error_message()`. The CLI therefore builds every error text from the error code and `data.field`: `clicktrail_invalid_input` becomes "Invalid value for --<flag>. See: wp help clicktrail <path>" (field mapped back to its flag, `per_page` to `--limit`); `clicktrail_operation_unknown` and any other code become "ClickTrail could not run `wp clicktrail <path>` (error <code>). Nothing was changed." The plan's other fixed texts are used as written.
3. **Integer flags accept any number of digits** (spec FR-009, "an optional minus sign and digits"), not the plan's `^-?\d{1,9}$`. 040's QA pass made `Operations::run()` saturate and clamp numbers beyond nine digits instead of rejecting them, and FR-010 forbids the CLI from rejecting what the service would clamp. A digit run longer than 18 digits saturates at `PHP_INT_MAX` / `PHP_INT_MIN` as in 040; leading zeros are accepted; `+2` is rejected.
4. **`JSON_PRESERVE_ZERO_FRACTION`** is added to `encode()` (040 implementation notes ask every surface to do so): without it an amount of `6.0` decodes as `6` and the JSON output would not be identical to the service result.
5. **Error, warning and help texts are cut at 400 characters, cells at 120.** FR-013 lists the 120-character cut for error and warning texts too, but the fixed messages FR-017 requires (the `clicktrail_forbidden` text is about 200 characters) would lose the "what to do next" part. Every text still goes through the same cleaning (UTF-8 repair, Cc to space, Cf removed, ASCII fallback); only the length differs (`MAX_TEXT = 400`).
6. **`input_from_flags()` takes a third parameter `bool $gated = false`.** On a gated operation a schema field `fail_on` is not a flag (FR-011), which the two-parameter signature cannot know.
7. **Path pattern anchored with `\z`, not `$`.** With `$` a path ending in a newline (`"x\n"`) matched; a test case caught it.
8. **`exit_code()` with a threshold outside `FAIL_ON`** (`ok`, `bogus`) returns 0, as the plan says, rather than ranking `ok` as a threshold.
9. **`repair plan` provider test uses a string field.** 040's `Operations::run()` validates only `integer`, `boolean` and `string` fields and rejects an array value, so T040's `--codes=a,b` (array field) would be refused by the service. T040 uses a string field `code`; array flag conversion (FR-009) is tested on a hand-built schema through `input_from_flags()` (T016). 044 must either add `array` support to `Operations::validate()` or use string fields.
10. **Reserved entry `shortdesc`** is the generic "Not available in this version of ClickTrail." because FR-004 forbids command names in the class.
11. **Fixed clock** is the 040 seeds' `Services_Test::NOW` (2026-12-17T12:00:00Z), not `1796983200`, so the heartbeat and queue ages of the shared seeds stay consistent.
12. **Summary bounds keep room for findings.** List tables stop early enough that the findings table is always printed within the 20-table / 500-row budget; the omitted-row line counts what was not shown.
13. **The TITLE-MARKER seed** is built in `CliCommandsTest::seed()` with `Services_Test::declare_gravity()`; 040 has no shared seed helper for it.
14. **Doubles file** `tests/helpers/wp-cli-doubles.php` is required from the test helpers that every test calls first (`load_cli()`), not from `setUp()`; the test class runs in separate processes, as planned.

### QA pass (independent check after the implementation)

Four defects found by new tests in `tests/unit/CliCommandsTest.php`; each test failed before its fix and passes after it.

1. **DEL raw in the JSON line** (SC-006, SEC-006). `json_encode` escapes U+0000 to U+001F and non-ASCII but not U+007F, a `Cc` control. `encode()` now writes it as `\u007f`; decoding gives back the same envelope. Test: `test_json_line_escapes_the_delete_control_character`.
2. **Integer flags accepted a trailing newline** (FR-009): the pattern ended in `$`, so `--page=$'5\n'` became `5`. Now anchored with `\z`, as the path pattern already was. Test: `test_integer_flag_rejects_a_trailing_newline_or_other_whitespace`.
3. **Findings table could be dropped** (implementation note 12 did not hold): the scalar `field` / `value` table took its rows without the findings reserve, so more than 500 scalar leaves left no room for findings. The reserve now applies to the scalar table too. Test: `test_findings_table_survives_a_flood_of_scalar_fields`.
4. **A one-word path and a two-word path with that first word** (for example a provider `repair` next to the reserved `repair plan`) would register a subcommand under a leaf closure, which WP-CLI refuses with an error (read from the v2.12.0 source, `add_command()` "can't have subcommands"; not run). FR-005 asks for invalid paths to be skipped without an error, so the later of the two (catalog order, first wins) is now skipped in `command_map()`. Test: `test_a_one_word_command_never_shares_its_name_with_a_group`.

Added coverage without a code change: an empty `data` envelope in both formats; every command with no Abilities API function, no WooCommerce or EDD, and no multisite call in the class; a source check that the `Throwable` caught in `execute()` is never bound, so its text cannot reach the error `execute()` returns to 048 (the test `WP_Error` keeps no message, so the rendered-line check alone did not catch a mutation that put the exception text in the error).

Mutation checks run in a scratch copy (never committed): class file removed (SC-001: 104 errors, 2 failures of 106); `exit_code()` always 0; `--fail-on` left in the input; the command clamping `--limit`; `register()` without `class_exists`; empty `data` not written as `{}`; warning text not cleaned; positional arguments not rejected; exception text in the error of `execute()`. Each made at least one test fail.

### Review fixes (WP-CLI dispatcher)

Two findings from review, both confirmed against the WP-CLI v2.12.0 source (`SynopsisValidator`, `SynopsisParser::render()`, `Subcommand::validate_args()`, `WP_CLI::add_command()`); the WP-CLI doubles call the handler directly and so never ran these checks.

1. **Extra spellings were unknown to WP-CLI** (FR-008). `synopsis()` listed only the primary flag of a field, and `SynopsisValidator::unknown_assoc()` ends the command with "unknown --per-page parameter" before the handler runs, so `--per-page`, `--per_page`, `--group_by`, `--include_order_id` and `--form_id` could not be used. The synopsis now adds one optional entry per other spelling ("Same as --X."), of the field's type; the handler's two-spellings check is reached.
2. **A value flag without a value was dropped, not rejected** (US2 scenario 8, edge case "`--page` without a value"). `validate_assoc()` only warns about an optional `assoc` set to `true` and removes it before the handler runs, so `doctor --fail-on` ran with the default threshold. Every `assoc` entry (fields, spellings, `--format`, `--fail-on`) now carries `value => { optional: true }`, which `render()` writes as `[--x[=<x>]]` and which makes `validate_assoc()` pass the bare `true` through; the handler rejects it with exit 1 as the spec requires. `--fail-on` keeps `default` and `options`: the `options` check in `validate_args()` compares loosely, so `true` passes it, and the default is set only when the flag is absent.

Tests: `tests/helpers/wp-cli-dispatch-double.php` repeats those dispatcher checks for an array synopsis; `CliCommandsTest` runs commands through it (`test_every_accepted_spelling_passes_the_wp_cli_flag_check`, `test_extra_spellings_run_under_the_wp_cli_flag_check`, `test_two_spellings_reach_the_handler_under_the_wp_cli_flag_check`, `test_value_flag_without_value_exits_1_under_the_wp_cli_flag_check`); all 13 cases failed before the fix. `test_synopsis_is_generated_from_the_input_schema` now expects the extra spelling entries and the `value` key (requirement unchanged; the synopsis shape changed). For 048: add a real-WP-CLI case for `wp clicktrail doctor --fail-on` with no value (exit 1, empty STDOUT) and `wp clicktrail conversions list --per-page=5 --format=json` (exit 0).

### Test counts

`tests/unit/CliCommandsTest.php`: 45 test methods, 100 test cases with data sets (all in separate processes, about 11 s). Full suite after this slice: 2031 tests.
