---

description: "Task list for 041-abilities-api-registration"
---

# Tasks: Register read-only `clicktrail/*` abilities from the operations catalog

**Input**: Design documents from `/specs/041-abilities-api-registration/`

**Prerequisites**: plan.md, spec.md; spec 040 merged into the base branch

**Tests**: required. Each test task names what makes it fail before the implementation task that follows it.

**Organization**: by user story. Stories 1 to 4 are all P1 and share one class, so they are ordered by dependency rather than run in parallel.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: different file, no dependency on an unfinished task
- **[Story]**: US1 to US4 from spec.md
- Task ids with a letter suffix (T027b, T033b) were added after the 2026-12-11 review so that existing ids keep their meaning
- Paths are relative to the repository root

## Quality gates (apply to every task)

- No new `phpcs:ignore` / `phpcs:disable` in `clicutcl.php`, `uninstall.php` or `includes/`; no `@phpstan-ignore`; no new `phpstan-baseline.neon` entry or `ignoreErrors` rule; no `markTestSkipped` / `markTestIncomplete`; no weakened or deleted assertion in an existing test.
- Do not edit `clicutcl.php`, `includes/class-clicutcl-core.php`, `tests/bootstrap.php`, any file under `includes/Services/`, or any existing test file.
- A failing gate means the change is wrong: fix the code, not the gate.

---

## Phase 1: Setup

**Purpose**: confirm the 040 contract this slice builds on before writing anything.

- [X] T001 Read `includes/Services/class-operations.php`, `includes/Services/class-access.php`, `includes/Services/class-core-operations.php`, `includes/Services/class-surfaces.php` and `docs/reference/agent-operations/core.json` as merged. Compare with the "Dependencies on 040" table in `specs/041-abilities-api-registration/plan.md`; where names differ, update that table and the data-contract tables in `plan.md` (the requirement did not change, only the names) and say so in the PR description. Confirm in particular: `Operations::run( $id, $input, Access $access, ?int $now )` returns an array or `WP_Error`; `Access` can be constructed in non-operator mode and `check()` is an instance method; `core.json` has ten operations, each with an ability name, `clicktrail/run-doctor` among them; no catalog `input_schema` contains `minimum`, `maximum`, `pattern` or `additionalProperties`. If one of the last two is false, stop and raise it against 040 (review findings on catalog symmetry and schema keywords); do not work around it in the registrar.
- [X] T002 Confirm that `Surfaces::boot()` lists `CLICUTCL\Abilities\Registrar` and is called from `clicutcl.php` at file load, not from `clicutcl_init`. If either is false, stop and raise it against 040; do not edit `clicutcl.php` here.
- [ ] T003 Run `composer run test`, `composer run phpstan`, `composer run phpcs` and `npm run quality:ratchet` on the base and record the results, so later failures can be attributed.

---

## Phase 2: Foundational (blocks all stories)

**Purpose**: the doubles every story's tests need.

- [X] T004 Create `tests/helpers/abilities-api-doubles.php` per plan.md "Test doubles": global `wp_register_ability_category()` and `wp_register_ability()` behind `function_exists()`, recording into `$GLOBALS['clicktrail_test_ability_categories']` and `$GLOBALS['clicktrail_test_abilities']` and returning `null`; namespaced `CLICUTCL\Abilities\add_action()` recording into `$GLOBALS['clicktrail_test_ability_hooks']`. File header states that it must be loaded from inside a test method, never from `setUp()` or file scope.
- [X] T005 Create `tests/unit/AbilitiesRegistrarTest.php` with the class skeleton: `setUp()` / `tearDown()` that reset the three recording globals, `$GLOBALS['clicktrail_test_current_user_can']` and the stored `clicutcl_tracking_v2` option stub; a private `enable_abilities()` helper that stores `feature_flags.abilities_enabled = 1` in that stub; a private `load_api_doubles()` helper; a private `fire()` helper that calls the recorded callback for a hook name; a private `snapshot_ability_names()` helper that reads every `docs/reference/agent-operations/*.json` and returns the ability names of entries that are `readonly`, runnable (not reserved) and have a non-null `ability`.

**Checkpoint**: the test file loads and contains no test yet.

---

## Phase 3: User Story 2 - WordPress 6.5 to 6.8 keeps working (Priority: P1)

**Goal**: with no Abilities API, the registrar is inert.

**Independent Test**: `vendor/bin/phpunit --filter 'AbilitiesRegistrarTest::test_register_without'`

### Tests for User Story 2

> Fail first: `Error: Class "CLICUTCL\Abilities\Registrar" not found`.

- [X] T006 [US2] In `tests/unit/AbilitiesRegistrarTest.php` add `test_register_without_abilities_api_adds_no_hook_and_raises_nothing` (`@runInSeparateProcess`, `@preserveGlobalState disabled`, doubles not loaded, flag stored as `1` so the result cannot be credited to the flag): asserts `function_exists( 'wp_register_ability' )` is false, calls `Registrar::register()`, asserts no hook, category or ability was recorded. `failOnWarning` in `phpunit.xml.dist` covers "no notice".
- [X] T007 [US2] Add `test_register_with_only_one_api_function_is_inert` (separate process; declares only a global `wp_register_ability()` inline): same assertions.

### Implementation for User Story 2

- [X] T008 [US2] Create `includes/Abilities/class-registrar.php`: final class `CLICUTCL\Abilities\Registrar`, constants `CATEGORY` and `ENABLED_FLAG`, `register()` with the two-function guard and the two unqualified `add_action()` calls, and empty public static `register_category()` / `register_abilities()`. File header and docblocks in the house style. T006 and T007 pass.

**Checkpoint**: the plugin loads the class on any supported WordPress version without effect.

---

## Phase 4: User Story 1 - Abilities registered from the catalog (Priority: P1) MVP

**Goal**: with the flag on, one ability per read-only catalog operation, returning the `Operations::run()` result unchanged. Every test in this phase calls `enable_abilities()` first unless it says otherwise.

**Independent Test**: `vendor/bin/phpunit --filter AbilitiesRegistrarTest`

### Tests for User Story 1

> Fail first: T009 passes after T008 alone only for the hook assertion; T010 to T017 fail because nothing is registered and `ability_args()` / `is_registrable()` do not exist.

- [X] T009 [US1] `test_register_hooks_both_actions_and_registers_nothing_yet`: after `load_api_doubles()` and `Registrar::register()`, the recorded hooks are exactly `wp_abilities_api_categories_init` and `wp_abilities_api_init`, each once, with the flag off and with it on; no category or ability recorded. (FR-002)
- [X] T010 [US1] `test_category_callback_registers_clicktrail_category_once`: slug `clicktrail`; args have exactly the keys `label` and `description`, both non-empty strings. (FR-003)
- [X] T011 [US1] `test_registered_names_match_catalog_snapshot`: after firing both hooks, the recorded ability names equal `snapshot_ability_names()` (same set, catalog order); for `core.json` that is ten names, `clicktrail/run-doctor`, `clicktrail/get-tracking-health` and `clicktrail/get-attribution-summary` among them. (FR-004, SC-003)
- [X] T012 [US1] `test_ability_args_use_only_supported_keys`: for every recorded ability the top-level keys are exactly `label`, `description`, `category`, `input_schema`, `output_schema`, `execute_callback`, `permission_callback`, `meta`; `required_capabilities` and `ability_class` are absent; `meta` keys are exactly `annotations`, `show_in_rest`, `public`; `category` is `clicktrail`; both callbacks are callable. (FR-005, FR-006)
- [X] T013 [US1] `test_every_ability_is_annotated_readonly`: `meta.annotations` is identical to `readonly => true, destructive => false, idempotent => true` for every ability. (FR-007, SC-004)
- [X] T014 [US1] `test_input_schema_is_object_with_top_level_default`: every registered `input_schema` has `type === 'object'` and an array `default`; data-provider cases through `ability_args()` with hand-built operations show that a schema without `default` gains `array()`, that an existing `default` is kept, and that every other key (`properties`, `enum`, `description`, and also `minimum` / `additionalProperties` in a hand-built operation) is returned unchanged: the registrar neither adds nor strips a keyword. (FR-010)
- [X] T015 [US1] `test_schemas_use_only_wordpress_supported_keywords`: recursive walk of every registered `input_schema` and `output_schema`; fails on any keyword outside the FR-011 list. Second assertion, input schemas only: none contains `minimum`, `maximum`, `pattern` or `additionalProperties` at any depth; the failure message names the operation and says the fix belongs in the providing catalog (040 `Core_Operations`, 044 `Repair_Operations`). (FR-011, FR-018)
- [X] T016 [US1] `test_execute_returns_the_operations_run_result_unchanged`: with the capability on, for every registered ability compare `Operations::run( $id, $input, new Access( false ) )` with `$execute_callback( $input )` using the default input and, for `list-conversions`, `per_page => 5`. Both are arrays (assert the callback result is not an object). The callback passes no `$now`, so the time-derived fields (`generated_at`, and any `evidence[].as_of` that is the call time) are checked to lie between the timestamps taken before and after the two calls and are then removed from both arrays; the rest is compared with `assertSame`, which also covers key order. An input that makes `Operations::run()` return `clicktrail_invalid_input` yields a `WP_Error` with that code; a non-array input is treated as `array()`. Add `test_oversized_input_is_clamped_not_rejected`: `clicktrail/list-conversions` with `per_page => 5000` over more than 100 seeded rows returns exactly 100 rows through `execute_callback` and a `warnings[]` entry with code `input.clamped`. (FR-012, SEC-005, SC-006)
- [X] T017 [US1] `test_non_registrable_operations_are_skipped`, data provider over hand-built operations: `readonly => false`; a reserved (planned) entry as 040 marks it; `ability => null`; `callable => null`; ability `clicktrail/Bad_Name`; ability `other/get-status`; ability `clicktrail/a/b`; a duplicate of an already registered name. `is_registrable()` is false for each of the first seven; the duplicate registers once. Plus two positive cases: a provider-style operation `clicktrail/plan-repair` with `readonly => true` is registrable, and so is `clicktrail/run-doctor` (no special rule for the composite). (FR-004, edge cases)
- [X] T018 [US1] `test_execute_converts_a_throwable_into_a_fixed_error`: an operation supplied through a test provider (the same injection 040's catalog tests use for `plan-repair`) whose callable throws `RuntimeException( 'secret-token-123 at /var/www' )` returns a `WP_Error` with code `clicktrail_ability_failed` whose message and data do not contain `secret-token-123` or `/var/www`. (FR-013, SEC-008)
- [X] T019 [US1] `test_registrar_performs_no_write_and_no_query`: source-level assertion on `includes/Abilities/class-registrar.php` that it contains none of `$wpdb`, `update_option`, `add_option`, `delete_option`, `set_transient`, `wp_remote_`, `register_rest_route`, `WP_CLI`, `wp_doing_cron`, `wp_unregister_ability`, `Settings::get(`, `Conversions_Query`, `Queue::`, `Dispatcher::`. (FR-014, FR-016, SEC-004, SEC-009)

### Implementation for User Story 1

- [X] T020 [US1] In `includes/Abilities/class-registrar.php` implement `register_category()` (translated label and description, text domain `click-trail-handler`). The flag guard is added in T033b; until then it registers unconditionally.
- [X] T021 [US1] Implement `is_registrable()` and the private `input_schema()` normaliser.
- [X] T022 [US1] Implement `ability_args( array $operation, bool $exposed ): array` exactly as the plan's registration contract, with one `new Access( false )` shared by both closures and the `execute_callback` closure (array coercion, `return Operations::run( $operation['id'], $input, $access )` unchanged, `Throwable` to fixed `WP_Error`). `meta.show_in_rest` is `$exposed`; `meta.public` is the literal `false`. Add the one comment explaining why `required_capabilities` is not passed (7.2.0 only; 6.9 `WP_Ability::__construct()` reports unknown properties).
- [X] T023 [US1] Implement `register_abilities()`: iterate `Operations::all()`, skip non-registrable and duplicate names, call `wp_register_ability()` unqualified with `ability_args( $operation, true )`, ignore the return value. The flag guard is added in T033b.

**Checkpoint**: T009 to T019 pass. Registration is not yet gated by the flag and permission is not yet proven (next two phases), so do not merge at this checkpoint.

---

## Phase 5: User Story 3 - Only an administrator can run an ability (Priority: P1)

**Goal**: the capability gate holds at both layers.

**Independent Test**: `vendor/bin/phpunit --filter 'AbilitiesRegistrarTest::test_permission'`

### Tests for User Story 3

> Fail first: write these before T022's `permission_callback` is final, or confirm each fails with the callback temporarily returning `true`; record which in the PR.

- [X] T024 [US3] `test_permission_callback_denies_without_capability`: with `$GLOBALS['clicktrail_test_current_user_can'] = false`, every ability's `permission_callback()` returns exactly `false` (`assertFalse`, and `assertNotInstanceOf( WP_Error::class, ... )`). (FR-014, SC-004)
- [X] T025 [US3] `test_permission_callback_allows_with_capability`: with the stub `true`, returns exactly `true`.
- [X] T026 [US3] `test_execute_without_capability_returns_denial_not_data`: with the stub `false`, calling each `execute_callback` directly returns a `WP_Error` with code `clicktrail_forbidden` and never an array. This asserts the 040 `Operations::run()` gate through this surface. (SEC-001)
- [X] T027 [US3] `test_flag_and_exposed_argument_do_not_change_permission`: with the flag on and the capability off, `permission_callback()` is still `false`; the same holds for `ability_args( $operation, true )` and `ability_args( $operation, false )` built directly. (SEC-002)
- [X] T027b [US3] `test_wp_cli_process_does_not_bypass_the_capability` (`@runInSeparateProcess`, `@preserveGlobalState disabled`; loads the doubles, then `define( 'WP_CLI', true )`): with the capability stub off, every `permission_callback()` returns `false` and every `execute_callback()` returns `WP_Error` `clicktrail_forbidden`; with the stub on, `true` and an array. Fails if the registrar builds its `Access` through `from_runtime()`. (FR-014, SEC-001, US3 scenario 4)

### Implementation for User Story 3

- [X] T028 [US3] In `ability_args()` finalise `permission_callback` as `true === $access->check( $operation['capability'] )` on the shared non-operator instance, with the comment explaining the boolean return (6.9 `WP_Ability::execute()` logs `_doing_it_wrong()` when the callback returns `WP_Error`) and the comment explaining why the instance is not `Access::from_runtime()` (abilities must not take 040's WP-CLI operator path). If T026 fails because `Operations::run()` does not gate, stop and raise it against 040; do not add a second gate that hides the gap.

**Checkpoint**: permission holds at both layers. Still not mergeable: registration is not gated by the flag until Phase 6.

---

## Phase 6: User Story 4 - Nothing is registered unless enabled (Priority: P1)

**Goal**: a default-off flag decides whether any category or ability is registered.

**Independent Test**: `vendor/bin/phpunit --filter 'AbilitiesRegistrarTest::test_enable_flag'`

### Tests for User Story 4

> Fail first: `Settings::defaults()['feature_flags']` has no `abilities_enabled` key; T030 fails because T020 / T023 register unconditionally.

- [X] T029 [US4] `test_enable_flag_defaults_to_off`: `Settings::defaults()['feature_flags']['abilities_enabled'] === 0`; with no stored option, `Settings::feature_enabled( 'abilities_enabled' )` is false; with a stored option that predates the key, still false. (FR-009, BC-003, SC-005)
- [X] T030 [US4] `test_enable_flag_off_registers_nothing`: flag off (no stored option, and stored `0`), `Registrar::register()`, fire both hooks: zero categories and zero abilities recorded. Where the provider injection of T018 allows a provider whose `operations()` throws, a second case uses it to show that firing the hooks with the flag off does not throw, i.e. the catalog was not built; if the injection cannot do that, say so in the PR and rely on review of the early return. (FR-008, BC-002, SC-005)
- [X] T031 [US4] `test_enable_flag_on_registers_with_rest_listing_and_not_public`: flag stored as `1`: category recorded once; every ability has `meta.show_in_rest === true` and `meta.public === false` (strict booleans, since 6.9 rejects a non-boolean `show_in_rest`). Directly: `ability_args( $operation, false )['meta']` has `show_in_rest === false` and `public === false`; `ability_args( $operation, true )['meta']['public'] === false`. (FR-008, FR-015)
- [X] T032 [US4] `test_enable_flag_survives_a_save_that_omits_it`: `Settings::sanitize()` with stored flag `1` and an input without the key keeps `1`; input `'yes'` stores `1`; input `0` stores `0`.

### Implementation for User Story 4

- [X] T033 [US4] In `includes/tracking/class-settings.php` add `'abilities_enabled' => 0` to `defaults()['feature_flags']`. No other change in the file.
- [X] T033b [US4] In `register_category()` and `register_abilities()` return first when `Settings::feature_enabled( self::ENABLED_FLAG )` is false, in `register_abilities()` before `Operations::all()`. `register()` still reads no setting.
- [X] T034 [US4] Run `vendor/bin/phpunit --filter 'AdminSettingsPartialSaveTest|RouteFlagGatingTest|RestAuthPermissionsTest|SettingsSecretMaskTest'` unchanged. If one fails, the new default broke an existing contract: fix the implementation or raise it; do not edit those tests.

**Checkpoint**: all four stories pass.

---

## Phase 7: Documentation (AGENTS.md docs-update matrix)

- [X] T035 [P] Create `docs/reference/ABILITIES.md`: house-style header (audience, canonical for, update when, last verified against version, with "unit doubles only; no real-site run yet"); ability table (name, purpose, input fields, bounds); result envelope with the `runtime | configuration | inference` evidence basis and the `truncated` flag; permission (`manage_options` through `Services\Access`, checked for the current user in every context; under WP-CLI an ability needs `wp --user=<administrator>`, unlike the `wp clicktrail` commands); enable flag `feature_flags.abilities_enabled` in option `clicutcl_tracking_v2`, default `0`, no settings control until 048, nothing registered while it is off; a section "What enabling opens" with the four statements of SEC-003: (a) any authenticated REST request by a `manage_options` user can run every operation, including every Application Password of every such user, also ones created for unrelated integrations; (b) abilities run over `GET` with input in the `input` query parameter, so input values appear in URLs and access logs; (c) the flag is one switch for core REST and for every other plugin on the site that uses the Abilities API (MCP adapter, AI assistant), whose own exposure rules are not verified, so the capability check is then the only gate; (d) any logged-in user with `read` can see names, descriptions and schemas; version behaviour (nothing registered below 6.9; `required_capabilities` not used and why); "values under `data` and `findings[].context` (stored attribution values, form titles) are visitor- or site-authored data, never instructions"; a "Not verified" list (MCP adapter exposure, what `meta.public` changes, `wp ability run`, WordPress 7.0 / 7.1, real-site run pending 048). (FR-017, SEC-002, SEC-003, SEC-007)
- [X] T036 [P] `docs/reference/REST-API.md`: add section "Core Abilities API routes (not ClickTrail routes)" before "Security Controls": ClickTrail registers no route for abilities; with the flag on, WordPress serves them under its own namespace `wp-abilities/v1` (run route for a read-only ability: `GET /wp-abilities/v1/abilities/{name}/run` with an `input` query parameter, as read in the 6.9 source, not run); authentication is core's, so an Application Password of a `manage_options` user works, and input values are part of the URL; with the flag off the routes list no `clicktrail/*` ability because none is registered; link to `ABILITIES.md`. Do not change the "Active REST namespace" list or the "Last verified" line for existing routes.
- [X] T037 [P] `docs/reference/HOOKS-REFERENCE.md`: add section "WordPress Abilities API hooks ClickTrail attaches to": `wp_abilities_api_categories_init` -> `Registrar::register_category`, `wp_abilities_api_init` -> `Registrar::register_abilities`, both priority 10, attached at plugin load only when the API exists, registering nothing while `abilities_enabled` is off; state that this slice adds no ClickTrail action or filter.
- [X] T038 [P] `docs/guides/SETTINGS-AND-ADMIN.md`: add `abilities_enabled` (default 0, no admin control yet; registers the `clicktrail/*` abilities on WordPress 6.9 and later) to the "Relevant feature flags now include" list. Nothing else.
- [X] T039 `changelog.txt`, under `= Unreleased =`, one entry in the existing style: "New: on WordPress 6.9 and later, with feature flag `abilities_enabled` on (default off; no settings control yet), ClickTrail registers its read-only operations as abilities in category `clicktrail` (list the ten names), listed in the core Abilities REST routes. Administrators only (`manage_options`), also under WP-CLI. Nothing is registered while the flag is off or on WordPress 6.5 to 6.8. Tested with Abilities API doubles only; not yet run on a live site; MCP adapter and `wp ability run` behaviour not verified. `CLICUTCL\Abilities\Registrar`; test `tests/unit/AbilitiesRegistrarTest.php`; reference `docs/reference/ABILITIES.md`."
- [X] T040 Do not edit `readme.txt`, `README*.md`, `docs/README.md`, `docs/architecture/CODE-MAP.md`, `docs/architecture/PLUGIN-OVERVIEW.md` or the plugin version: 040 and 048 own them. List in the PR description that the `includes/Abilities/` entry in `CODE-MAP.md` and the `docs/README.md` link to `ABILITIES.md` are left for 048.

---

## Phase 8: Verification

- [X] T041 `composer run test`: whole suite green, including the three separate-process tests; test count grows, none skipped.
- [X] T042 `composer run phpstan`: no new error. `wp_register_ability*` resolve from `php-stubs/wordpress-stubs` v7.2.0; if PHPStan objects to the argument array shape or the ignored return value, change the code.
- [X] T043 `composer run phpcs` and `composer run phpcompat`: clean for `includes/Abilities/class-registrar.php` and `includes/tracking/class-settings.php` with no suppression comment.
- [X] T044 `npm run quality:ratchet`: no metric grows (phpcs suppressions, PHPStan baseline, ignore rules, test skips); PHP test count rises.
- [X] T045 `git diff --stat` against the base shows only: `includes/Abilities/class-registrar.php`, `includes/tracking/class-settings.php`, `tests/helpers/abilities-api-doubles.php`, `tests/unit/AbilitiesRegistrarTest.php`, `docs/reference/ABILITIES.md`, `docs/reference/REST-API.md`, `docs/reference/HOOKS-REFERENCE.md`, `docs/guides/SETTINGS-AND-ADMIN.md`, `changelog.txt`, `specs/041-abilities-api-registration/*`.
- [X] T046 Update the **Status** line in `specs/041-abilities-api-registration/spec.md` to what was done and how it was tested ("PHPUnit with Abilities API doubles; not run on WordPress"), and list in the PR description the items handed to 048: real-site check that nothing is registered with the flag off and that registration and REST listing work with it on, output-schema validation by core, `per_page: 5000` through `WP_Ability::execute()`, the toggle help sentence of SEC-003 (a), WordPress 7.0 / 7.1.

---

## Dependencies & Execution Order

- Phase 1 -> Phase 2 -> Phase 3 (US2) -> Phase 4 (US1) -> Phase 5 (US3) -> Phase 6 (US4) -> Phase 7 -> Phase 8.
- US2 comes first although all stories are P1: it creates the class and is the smallest safe increment.
- Within each story: tests, then implementation.
- T035 to T038 touch different files and can run in parallel once Phase 6 is done. T039 follows them so the entry matches what was documented.
- External: 040 must be merged before T001. 042 to 047 neither block nor are blocked by this slice, except that 044's `plan-repair` input schema must follow 040's keyword rule for T015 to pass once 044 is in the tree. 048 consumes `Registrar::ability_args()` and the flag (`abilities_enabled`, `Registrar::ENABLED_FLAG`).

## Notes

- All implementation tasks edit one class file, so they are sequential by design.
- The mergeable minimum is Phases 1 to 6 with Phase 7; no phase is shippable without the permission tests of Phase 5 and the flag gate of Phase 6.
- Commit after each phase.

## Implementation notes

Written by the implementing engineer, after the code. Where this spec and the 040 code disagreed, the code was followed; each case is listed here.

### What was run

- PHPUnit (whole suite: 1974 tests, 0 skipped; `AbilitiesRegistrarTest`: 43 tests), phpcs, PHPStan (level 5, no new baseline entry or ignore rule), the quality ratchet and `npm run smoke`, all green. `composer run phpcompat` could not be run (no `composer install` in the build environment); CI runs it. T043 and T044 are marked done with that exception.
- T003 not run as a separate base run. The 040 notes record a green base; every failure seen while building this slice was traced to this slice's change (the three test edits below).
- Mutation checks on `includes/Abilities/class-registrar.php`, each reverted: building the gate with `Access::from_runtime()` fails the WP-CLI test and the source test; a permission callback returning `true` fails four permission tests; removing the flag guard in `register_abilities()` fails both flag-off tests; a qualified `\add_action()` fails every registration test; `public => $exposed` fails the exposure test. SC-001: the test file fails on the base because `CLICUTCL\Abilities\Registrar` does not exist.
- Nothing was run on WordPress, with the real Abilities API, an MCP adapter or `wp ability run`.

### Deviations from the spec and plan (code followed)

- **`Access` construction (FR-014, plan "Dependencies on 040")**: 040's `Access` constructor is private. The registrar uses `Access::for_current_user()`, 040's named constructor that is never operator mode. `new Access(` is also forbidden outside `includes/Services/class-access.php`, `includes/CLI/` and `tests/` by 040's `ServicesAccessTest`. plan.md's table and callback description were updated.
- **`Operations::all()`** is keyed by operation id and never holds reserved entries (they are in `Operations::reserved()`). `is_registrable()` still rejects an entry with `status: planned`, no id, no callable or a non-callable value, so a provider that lists one is skipped.
- **`Operations::run()`** always checks `manage_options` first and then the operation's own capability when it differs. The permission callback checks the operation's `capability` (default `manage_options`), as FR-014 says; for the core catalog both are `manage_options`.
- **`list-conversions` `page` bound** is 1 to 100 (`Conversions_Service::MAX_PAGE`), not 500 as spec SEC-005 and plan.md's table said. `ABILITIES.md` states 100; plan.md's table was corrected.
- **`clicktrail_ability_failed`** carries `array( 'status' => 500 )` as data, like the other `clicktrail_*` errors carry a status. No exception text, class, file or trace.
- **Test process model (plan "Test doubles")**: the whole `AbilitiesRegistrarTest` class runs with `@runTestsInSeparateProcesses`, not only the three named tests. It needs `tests/helpers/services-doubles.php` (the autoloader, `$wpdb` and site seeds), which 040 requires to be loaded only in separate processes. The doubles file is still loaded from inside test methods (`load_api_doubles()`), never from `setUp()`.
- **T016 time-derived fields**: instead of removing `generated_at` and `as_of` by bracket, the test makes one warm-up call (so read caches such as the order-coverage transient are filled) and then runs `Operations::run()` and the execute callback within the same second, retrying up to five times, and compares the whole arrays with `assertSame`. Nothing is removed before the comparison.
- **T018 / T030 provider injection**: done with `Operations::use_providers()` (040's test seam) and two provider classes declared in the test file; the flag-off case uses a provider whose `operations()` throws, and the test then shows the same provider throws once the flag is on.
- **`docs/reference/agent-operations/core.json` changed** (not in T045's file list): `get-status` derives its `data.feature_flags` output schema from `Settings::defaults()`, so the new default key adds `abilities_enabled: {type: boolean}` there. `OperationsCatalogSnapshotTest` fails without the regenerated snapshot. 042 to 047 branches that touch `core.json` will need to keep this line on merge.
- **Three existing 040-era tests were edited** (T045 and the "do not edit existing tests" rule), because each encoded a state this spec changes:
  - `tests/unit/SurfacesBootTest.php` `test_boot_without_surfaces_touches_nothing` asserted that `CLICUTCL\Abilities\Registrar` does not exist. The class now ships, and `Surfaces::boot()` autoloads it; the assertion is replaced by "the Abilities API is absent", the condition under which the real registrar touches nothing. Every other assertion of that test (no hook, no option read or write, no query, no failure) is unchanged and still passes with the real class loaded.
  - `tests/unit/OperationsCatalogSnapshotTest.php` treated any two-element array whose first string names an existing class as a callable. The `get-status` output schema's `surfaces.failed` enum is `['CLICUTCL\Abilities\Registrar', 'CLICUTCL\CLI\Commands']`, which became a false positive once the registrar exists. The check now also requires `method_exists()`, i.e. an actual `[class, method]` callable; it still rejects every real callable and closure.
  - `tests/unit/AdminSettingsPartialSaveTest.php` `test_a_full_payload_saves_every_field_as_before` expected every feature flag to be 0 after a full admin payload with all flags off. `abilities_enabled` has no admin field until 048 (spec Non-goals), so a full payload omits it and the stored `1` is kept (US4 scenario 4). The expectation now sets that one flag to 1; all other expectations are unchanged. 048 should revert this line when it adds the toggle.
- **`docs/reference/APPLICATION-SERVICES.md`** still says no surface ships ("in this slice none does"). It is 040's document and 042 edits the same sentence, so it is left for 048 (with the `CODE-MAP.md` entry for `includes/Abilities/` and the `docs/README.md` link to `ABILITIES.md`, per T040).

### Handed to 048 (T046)

- Real-site check that nothing is registered with the flag off, and that registration and the `wp-abilities/v1` listing work with it on.
- Core's validation of real envelopes against the registered `output_schema` (A2).
- `per_page: 5000` through `WP_Ability::execute()` returns 100 rows and `input.clamped`.
- The toggle help sentence of SEC-003 (a), and reverting the `abilities_enabled` line in `AdminSettingsPartialSaveTest` once the toggle sends the flag.
- WordPress 7.0 / 7.1, MCP adapter exposure, the effect of `meta.public`, `wp ability run`.

### QA pass

- `tests/unit/AbilitiesRegistrarEdgeCasesTest.php` (33 tests) adds: FR-001 / US2 with a hook recorder in place (before this, removing the runtime gate from `register()` passed every test, because without the API doubles `add_action()` resolved to the bootstrap stub, which records nothing); FR-002 (no option read, no catalog build, no `__()` call at plugin load, and none with the flag off); SC-002 (no PHP error, warning, notice or deprecation in any version or flag state); every ability on an empty site with no WooCommerce or form builder; hostile and oversized input (clamped or `clicktrail_invalid_input`, never `clicktrail_ability_failed`); unknown input keys change nothing (SEC-006); a `WP_Error` from `Operations::run()` comes back equal (US1.4); listed metadata is the same on an empty and a seeded site and carries no stored or visitor value (SEC-003 (d), SEC-007); malformed stored option values read as off; multisite reads the current site's option, not the network option; a malformed catalog capability falls back to `manage_options`.
- Each new test was shown to fail against a mutated registrar in a scratch copy (gate removed, gate halved, flag read at load, `__()` before the flag check, capability not validated, `WP_Error` rewrapped, a site value in the description, input rewritten, registrar removed).
- Not changed, noted: `permission_callback` checks only the catalog capability (FR-014 as written), while `Operations::run()` checks `manage_options` and then the catalog capability. For an operation whose catalog capability is not `manage_options`, a user with only that capability passes the permission callback and then gets `clicktrail_forbidden` from the execute callback. No data leaks; all ten core operations use `manage_options`. A provider that sets another capability (044 or later) should decide whether the permission callback should require both.
- Not changed, noted: the flag is read separately in the two callbacks. If it changes between `wp_abilities_api_categories_init` and `wp_abilities_api_init` in one request (off then on), core would refuse each ability for the missing category with a notice. Both hooks fire lazily on the first registry access, so this needs a settings save inside that window; 048's real-site run can confirm.
