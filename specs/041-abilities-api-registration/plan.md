# Implementation Plan: Register read-only `clicktrail/*` abilities from the operations catalog

**Branch**: `041-abilities-api-registration` | **Date**: 2026-12-11 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `/specs/041-abilities-api-registration/spec.md`

## Summary

One new class, `CLICUTCL\Abilities\Registrar`, adapts the 040 operations catalog to the WordPress Abilities API. It is started by the 040 boot seam at plugin load and does nothing when the API is absent. One new feature flag, `abilities_enabled`, defaults to off; while it is off the registrar registers nothing. While it is on, it registers category `clicktrail` and one ability per read-only catalog operation, listed in core REST (`show_in_rest` true, `public` false). Permission is a non-operator `Services\Access` through `permission_callback` and again inside `Operations::run()`. No business logic, query or output shaping lives here.

## Technical Context

**Language/Version**: PHP >= 8.1

**Primary Dependencies**: WordPress >= 6.5 at runtime; the Abilities API (WordPress >= 6.9) is feature-detected. Spec 040 (`CLICUTCL\Services\*`). No new Composer or npm package.

**Storage**: none added. One new key in the existing option `clicutcl_tracking_v2` (`feature_flags.abilities_enabled`).

**Testing**: PHPUnit 9.6 (`composer run test`), hand-rolled WordPress stubs in `tests/bootstrap.php` (not edited), new doubles in `tests/helpers/abilities-api-doubles.php`. PHPStan level 5 with `php-stubs/wordpress-stubs` v7.2.0 (already in `composer.lock`, so the Abilities API functions and classes resolve without a new stub or ignore rule).

**Target Platform**: WordPress plugin, single site and multisite.

**Project Type**: WordPress plugin (single project).

**Performance Goals**: zero work on requests where `wp_abilities_api_init` does not fire. On requests where it fires: a settings read per callback (the option is already cached) and, only when the flag is on, one catalog build.

**Constraints**: quality ratchet (`tools/qa/quality-ratchet.js`): no new phpcs suppression in `includes/`, no `@phpstan-ignore`, no baseline or `ignoreErrors` growth, no skipped test. No edit to `clicutcl.php`, `includes/class-clicutcl-core.php` or `tests/bootstrap.php`.

**Scale/Scope**: one class (about 200 lines), ten abilities from `Core_Operations`, plus whatever read-only operations other providers supply.

## Constitution Check

`.specify/memory/constitution.md` is still the unfilled template, so the gates are the ones in `AGENTS.md`:

| Gate | Status |
|---|---|
| Tests fail on the base commit | Planned: `AbilitiesRegistrarTest` fails because the class does not exist; the settings-default assertion fails because the key does not exist |
| No loosened check | No suppression, baseline entry, ignore rule or skip is planned. If PHPStan reports anything, the code changes, not the config |
| Docs-update matrix | API/auth surface: `REST-API.md`, `HOOKS-REFERENCE.md`. Settings: `SETTINGS-AND-ADMIN.md` (one line). New reference: `ABILITIES.md`. File layout docs (`CODE-MAP.md`, `PLUGIN-OVERVIEW.md`) are owned by 040 and 048 by release design; noted in Complexity Tracking |
| Comments explain only what code cannot | Three comments are planned: why `required_capabilities` is not passed and why the permission callback returns `false` rather than `WP_Error` (both citing a read source), and why `Access` is built non-operator instead of through `from_runtime()` |

## Verification of external APIs

Every WordPress symbol the implementation calls, and where it was confirmed.

| Symbol | Used for | Confirmed in |
|---|---|---|
| `wp_register_ability( string $name, array $args ): ?WP_Ability` | register each ability | 7.2 stubs line 115611 (`@since 6.9.0`); 6.9 source `abilities-api.php` |
| `wp_register_ability_category( string $slug, array $args ): ?WP_Ability_Category` | register `clicktrail` | 7.2 stubs line 115867; 6.9 source |
| action `wp_abilities_api_init` | registration hook | 7.2 stubs docblocks; fired in 6.9 `WP_Abilities_Registry::get_instance()` |
| action `wp_abilities_api_categories_init` | category hook | 7.2 stubs docblocks; 6.9 `abilities-api.php` line 468 checks `doing_action()` for it |
| `add_action()`, `function_exists()` (PHP), `__()`, `is_wp_error()` | wiring, labels | 7.2 stubs lines 158283, 146451, 150119 |
| `WP_Error` | failure value | 7.2 stubs line 45029 |
| args `label`, `description`, `category`, `execute_callback`, `permission_callback`, `input_schema`, `output_schema`, `meta.annotations.{readonly,destructive,idempotent}`, `meta.show_in_rest` | ability definition | present in both the 7.2 docblock and 6.9 `prepare_properties()` |
| arg `meta.public` | always passed as `false` (explicit, so that `show_in_rest` never depends on its default) | 7.2 stubs (`@since 7.1.0`). On 6.9 `meta` goes through `wp_parse_args()` and extra keys are kept without notice (6.9 source). What `true` would change for clients was not verified, so it is never set |
| arg `required_capabilities` | **not used** | 7.2.0 only. 6.9 constructor: unknown property -> `_doing_it_wrong()` per ability |

Read-only references, not called by this slice: `wp_has_ability()`, `wp_get_ability()`, `wp_get_abilities()`, `WP_Ability::execute()`, `WP_Ability::check_permissions()` (all in the 7.2 stubs).

Assumptions (not verifiable from what was read):

- **A1**: WordPress 7.0 and 7.1 accept the same argument set as 6.9 and 7.2.
- **A2**: Core's `validate_output()` accepts a real 040 envelope against the registered `output_schema` (PHP empty arrays for empty objects and lists included). The unit suite has no `rest_validate_value_from_schema()`; 048 confirms on a real site.
- **A3**: Nothing in a normal request requests the abilities registry before plugins are loaded. The registry refuses to initialise before `init` (6.9 source), and plugin main files load before `init`, so hooks added at plugin load are always in time. Reasoned from source, not observed.
- **A4**: Any MCP adapter or `wp ability run` behaviour. No such symbol is in the stubs; nothing here depends on it.

## Dependencies on 040 (contract read from its plan)

`includes/Services/` does not exist on `main` yet. Shapes are those of `specs/040-application-services/plan.md` ("Classes", "Operations", "Envelope contract"), including the changes the 2026-12-11 review addressed to 040 (ten operations with both names; input-schema keyword rule; FR-010 operator rule). T001 compares against the merged code.

| 040 symbol | Shape | Used for |
|---|---|---|
| `Services\Surfaces::boot()` | called once from `clicutcl.php` at file load; for each listed class name, `class_exists()` then `::register()` | starts the registrar; lists `CLICUTCL\Abilities\Registrar` already |
| `Services\Operations::all(): array` | list of operation arrays in stable order, merged from provider classes that exist. The 040 plan does not say whether a reserved name with no provider also appears in it (`reserved()` lists those); such an entry has no callable, so `is_registrable()` skips it either way | source of abilities |
| operation array (040 FR-034) | `id: string`, `ability: ?string`, `cli: ?string`, `label: string`, `description: string`, `schema: string`, `input_schema: array`, `output_schema: array`, `capability: string`, `readonly: bool`, `callable: callable` (absent or null on a reserved entry) | one ability each |
| `Services\Operations::run( string $id, array $input, Access $access, ?int $now = null )` | returns `array` (the envelope) or `\WP_Error`. Checks `$access` first (`clicktrail_forbidden`, 403), returns `clicktrail_operation_unavailable` for a reserved id, `clicktrail_invalid_input` for a bad enum or date; clamps out-of-range numbers with warning `input.clamped`; ignores unknown keys. The single clamp and validation point | execute callback; `$now` is not passed |
| `Services\Access` | `final`, private constructor; `static from_runtime(): self`, `static for_current_user(): self` (never operator), `static operator(): self` (call sites restricted to `includes/Services/class-access.php`, `includes/CLI/`, `tests/`); instance `check( string $capability = self::CAPABILITY )` returning `true` or `\WP_Error( 'clicktrail_forbidden' )`; never exits, never sends JSON. Operator mode only from `from_runtime()` under 040 FR-010 and `operator()` | permission and execute callbacks, always as `Access::for_current_user()` (as built; the draft said `new Access( false )`) |
| catalog `input_schema` (040 plan, operation definition) | only `type`, `properties`, `enum`, `default`, `description`, `format`; no `minimum` / `maximum` / `pattern` / `additionalProperties`; bounds stated in `description` | registered as is (FR-010); checked by FR-018 |
| `docs/reference/agent-operations/core.json` | `operations[]` with `id`, `ability`, `cli`, `readonly`, `capability`, the schemas; `reserved[]` with `status: planned` | snapshot the test compares names against |

`Result` and `Result::to_array()` are internal to 040: `Operations::run()` already returns the array, so this slice never sees a `Result`.

If 040 lands with other names, only `Registrar` and its test change. If 040 names the `Access` constructor argument differently, the registrar passes whichever value disables operator mode; it never calls `Access::from_runtime()`.

## Design

### Class and file

`includes/Abilities/class-registrar.php`, class `CLICUTCL\Abilities\Registrar` (final, static methods, no state). The autoloader maps the namespace to this path without change.

```text
Registrar::CATEGORY         = 'clicktrail'
Registrar::ENABLED_FLAG     = 'abilities_enabled'

public static register(): void
    if ! function_exists( 'wp_register_ability' ) or ! function_exists( 'wp_register_ability_category' ): return
    add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) )
    add_action( 'wp_abilities_api_init', array( self::class, 'register_abilities' ) )

public static register_category(): void
    if ! Settings::feature_enabled( self::ENABLED_FLAG ): return
    wp_register_ability_category( self::CATEGORY, array( 'label' => __( 'ClickTrail', ... ), 'description' => __( ... ) ) )

public static register_abilities(): void
    if ! Settings::feature_enabled( self::ENABLED_FLAG ): return        // before Operations::all()
    $seen = array()
    foreach Operations::all() as $operation:
        if ! self::is_registrable( $operation ) or isset( $seen[ $operation['ability'] ] ): continue
        $seen[ $operation['ability'] ] = true
        wp_register_ability( $operation['ability'], self::ability_args( $operation, true ) )

public static is_registrable( array $operation ): bool
    readonly === true, not a reserved (planned) entry, callable is callable,
    ability matches /^clicktrail\/[a-z0-9-]+$/

public static ability_args( array $operation, bool $exposed ): array      // pure; see contract below

private static input_schema( array $schema ): array
    forces 'type' => 'object'; adds 'default' => array() when absent; changes nothing else
```

Rules the code must follow:

- `add_action()` is called unqualified (no leading backslash, no `use function`). The unit double is a namespaced function `CLICUTCL\Abilities\add_action()`; PHP resolves an unqualified call there first. A qualified call would bypass the double and the tests would record no hook, so the tests catch a violation.
- `register()` touches nothing but `function_exists()` and `add_action()`: it runs at plugin load, before translations and before `clicutcl_init`. The flag is read in the callbacks, not here.
- With the flag off both callbacks return before any registration call and before `Operations::all()`.
- The class never references `WP_CLI`, `wp_doing_cron()` or `Access::from_runtime()`.
- The return value of `wp_register_ability()` is ignored. Core already reports the reason through `_doing_it_wrong()`.
- No `try`/`catch` around registration; only around the service call inside `execute_callback`.

### Hooks

| Hook | Type | Owner | Callback | Priority |
|---|---|---|---|---|
| `wp_abilities_api_categories_init` | action | WordPress >= 6.9 | `Registrar::register_category` | 10 |
| `wp_abilities_api_init` | action | WordPress >= 6.9 | `Registrar::register_abilities` | 10 |

No ClickTrail action or filter is added.

### Data contract: ability registration arguments

`Registrar::ability_args()` returns exactly this (PHP array shown as JSON; callbacks shown as descriptions):

```json
{
  "label": "string, from operation.label",
  "description": "string, from operation.description",
  "category": "clicktrail",
  "input_schema": { "type": "object", "properties": {}, "default": {} },
  "output_schema": { "...": "operation.output_schema, unchanged" },
  "execute_callback": "callable( mixed $input = null ): array|WP_Error",
  "permission_callback": "callable( mixed $input = null ): bool",
  "meta": {
    "annotations": { "readonly": true, "destructive": false, "idempotent": true },
    "show_in_rest": true,
    "public": false
  }
}
```

`show_in_rest` is `$exposed` (the registrar passes `true`; the parameter exists so the builder reads no setting and tests can call it either way). `public` is `false` whatever `$exposed` is. No `required_capabilities`, no `ability_class`, no other `meta` key.

Callback behaviour:

Both closures share one `$access = Access::for_current_user()` (non-operator; 040's constructor is private), created in `ability_args()`:

- `permission_callback`: `return true === $access->check( $operation['capability'] );`
- `execute_callback`: coerce non-array input to `array()`; inside `try`, `return Operations::run( $operation['id'], $input, $access );` (array envelope or `WP_Error`, unchanged; no `$now`, no `to_array()`); `Throwable` -> `new WP_Error( 'clicktrail_ability_failed', __( 'The ClickTrail operation could not be completed.', 'click-trail-handler' ) )`. The `clicktrail_` error-code prefix matches the 040 codes.

Why not `Access::from_runtime()`: under 040 FR-010 it returns operator mode in a WP-CLI process with no current user. An ability can be reached in such a process by code that is not the operator's command (`wp eval`, an MCP STDIO transport, a plugin running during `wp cron event run`). A fixed non-operator instance makes every ability call depend on `current_user_can()`.

### Data contract: abilities and input schemas

Owned by 040's `Core_Operations`; reproduced here because this slice's tests and `ABILITIES.md` rely on them. The registrar reads them from the catalog and hard-codes none. Fields and limits are from the 040 plan (per-operation sections) and are confirmed against `core.json` when 040 merges.

| Ability (operation id) | Input fields (all optional) | Limits enforced by `Operations::run()` and the service |
|---|---|---|
| `clicktrail/get-status` | none | - |
| `clicktrail/list-integrations` | `kind: enum` | - |
| `clicktrail/get-tracking-health` | none | - |
| `clicktrail/get-attribution-summary` | `days: integer`, `model: enum`, `event: enum` | `days` 1 to 90, default 30; at most 5 000 rows walked, at most 50 groups; `truncated` when the row cap is reached |
| `clicktrail/list-conversions` | `per_page: integer`, `page: integer`, `from`, `to` (`format: date`), `integration: string`, `event: enum`, `status: enum`, `include_order_id: boolean` | `per_page` 1 to 100, default 20; `page` 1 to 100 (`Conversions_Service::MAX_PAGE` as built; the draft said 500); `order_id` only when `include_order_id` is true |
| `clicktrail/get-delivery-health` | none | - |
| `clicktrail/inspect-form` | `builder: enum`, `form_id: integer`, `limit: integer` | `limit` 1 to 100, default 50; `truncated` when more forms exist |
| `clicktrail/check-consent` | none | - |
| `clicktrail/get-compatibility` | none | - |
| `clicktrail/run-doctor` (`doctor`) | none | at most 100 findings |
| `clicktrail/plan-repair` (044, when present) | `codes: string[]`, `source: enum`, `limit: integer` | `limit` 1 to 50; bounded by 044 |

Out-of-range numbers are clamped inside `Operations::run()` and reported as warning `input.clamped`; a value outside an enum or a malformed date returns `clicktrail_invalid_input`; unknown keys are ignored (040 FR-021). That is the only place bounds are applied. Catalog input schemas declare types, enums, defaults and descriptions only, so core's validator never rejects a number the service would clamp or a key the service would ignore, and an ability and the matching `wp clicktrail` command behave the same for the same input. FR-018's test enforces this on what is registered; 048 asserts it on a real site (`per_page: 5000` through `WP_Ability::execute()` returns 100 rows and `input.clamped`).

Example `input_schema` as registered for `clicktrail/list-conversions` (abridged to three fields):

```json
{
  "type": "object",
  "properties": {
    "per_page": { "type": "integer", "default": 20, "description": "Rows per page, 1 to 100. Values outside the range are clamped." },
    "page": { "type": "integer", "default": 1, "description": "Page, 1 to 500. Values outside the range are clamped." },
    "include_order_id": { "type": "boolean", "default": false }
  },
  "default": {}
}
```

### Data contract: output (040 result envelope)

Every ability returns the same envelope (040 FR-001 to FR-007), as the array `Operations::run()` returns; `data` differs per operation. The registrar passes `operation.output_schema` through unchanged. Expected shape:

```json
{
  "type": "object",
  "properties": {
    "schema": { "type": "string" },
    "generated_at": { "type": "string" },
    "status": { "type": "string", "enum": ["ok", "attention", "critical"] },
    "data": { "type": "object" },
    "findings": {
      "type": "array",
      "items": {
        "type": "object",
        "properties": {
          "code": { "type": "string" },
          "severity": { "type": "string", "enum": ["critical", "high", "medium", "low", "info"] },
          "basis": { "type": "string", "enum": ["runtime", "configuration", "inference"] },
          "message": { "type": "string" },
          "context": { "type": "object" },
          "source": { "type": "string" }
        }
      }
    },
    "evidence": {
      "type": "array",
      "items": {
        "type": "object",
        "properties": {
          "id": { "type": "string" },
          "basis": { "type": "string", "enum": ["runtime", "configuration", "inference"] },
          "as_of": { "type": ["string", "null"] },
          "summary": { "type": "string" }
        }
      }
    },
    "warnings": {
      "type": "array",
      "items": { "type": "object", "properties": { "code": { "type": "string" }, "message": { "type": "string" } } }
    },
    "truncated": { "type": "boolean" }
  }
}
```

`schema` holds the envelope id `clicktrail/<name>.v1`; times are UTC `YYYY-MM-DDTHH:MM:SSZ`. `list-conversions` rows carry `interaction{type,provenance}` and `origin{type,provenance}` (unknown until 045). `findings[].source` is present only in `run-doctor` output. `findings[].message` is a fixed template per code in 040 and carries no stored or site-authored text; the registrar does not touch it. Failure values are `WP_Error` (`clicktrail_forbidden`, `clicktrail_invalid_input`, `clicktrail_operation_unknown`, `clicktrail_operation_unavailable`, `clicktrail_ability_failed`), never an envelope with an error flag.

### Settings change

`includes/tracking/class-settings.php`, `defaults()`:

```php
'feature_flags' => array(
	// existing six keys unchanged
	'abilities_enabled' => 0,
),
```

Nothing else in the file changes. `sanitize()` already iterates `array_keys( $defaults['feature_flags'] )`, casts to `0`/`1`, and keeps the stored value when the key is not sent; `merge_defaults()` fills the key for existing sites; `feature_enabled()` reads it. `includes/admin/class-admin.php` reads specific flags by name, so the unified admin settings and the checklist are unaffected. `tests/unit/AdminSettingsPartialSaveTest.php` loops over all flag keys when seeding; the task list runs it unchanged to confirm.

### Reuse

| Existing | How it is used |
|---|---|
| `includes/Services/class-operations.php` (040) | the only source of abilities |
| `includes/Services/class-access.php` (040) | the only permission check, always as a non-operator instance |
| the array returned by `Operations::run()` (040) | the only output shape; `Result` itself is not referenced |
| `includes/tracking/class-settings.php` | `feature_enabled()`; one new default |
| `docs/reference/agent-operations/core.json` (040) | expected names in the unit test |
| `includes/class-autoloader.php` | resolves `CLICUTCL\Abilities\Registrar` as is |
| `tests/bootstrap.php` | `current_user_can()` toggle (`$GLOBALS['clicktrail_test_current_user_can']`), `WP_Error`, `is_wp_error()`, `__()`, `get_option()` |

### Test doubles

`tests/helpers/abilities-api-doubles.php`. Declares:

- global `wp_register_ability_category( $slug, $args )` and `wp_register_ability( $name, $args )`, each behind `function_exists()`: append to `$GLOBALS['clicktrail_test_ability_categories']` / `$GLOBALS['clicktrail_test_abilities']` and return `null`.
- namespaced `CLICUTCL\Abilities\add_action( $hook, $callback, $priority = 10, $accepted_args = 1 )`: appends to `$GLOBALS['clicktrail_test_ability_hooks']`. Needed because `add_action()` in `tests/bootstrap.php` is a no-op that records nothing.

Loading rules, which follow the existing `tests/helpers/delivery-resilience-doubles.php` precedent:

- "API present" tests call a private `load_api_doubles()` helper (`require_once`) at the start of the test method, never from `setUp()` or the top of the file.
- "API absent" and "only one function exists" tests are annotated `@runInSeparateProcess` and `@preserveGlobalState disabled` and do not load the file (the partial case declares one global function inline). A child process starts from `tests/bootstrap.php`, where the functions do not exist.
- PHP binds an unqualified namespaced call to the global function the first time the call site runs if no namespaced function exists yet. `Registrar::register()` cannot reach its `add_action()` call before the doubles file is loaded, because both registration functions are declared by that same file. So test order, including 040's seam test calling `Registrar::register()` earlier or later in the same process, does not change the outcome.

Once loaded, the two global doubles stay defined for the rest of the main PHPUnit process. Other tests that call `Registrar::register()` afterwards (040's seam test) only record a hook in a global they do not read.

The "WP-CLI process" test (SEC-001) is a third separate-process test: it loads the doubles, calls `define( 'WP_CLI', true )` and checks both callbacks with the capability toggle off and on. A separate process is needed because the constant cannot be undefined afterwards.

Catalog input for most tests is the real `Operations::all()` with the flag stored as `1`; provider pickup and skip rules are tested through `Registrar::is_registrable()` and `ability_args()` with hand-built operation arrays.

### Documentation

- `docs/reference/ABILITIES.md` (new): audience and "canonical for" header in the house style; table of abilities with input fields and bounds; the envelope; permission rule (capability always, also under WP-CLI: use `wp --user=<administrator>`); enable flag and default; a section "What enabling opens" with SEC-003 (a) to (d) in plain words (every Application Password of every `manage_options` user can run every operation; inputs travel in URLs and reach access logs; one switch for REST and for any other plugin that uses the Abilities API, after which the capability check is the only gate; names and schemas visible to `read` users); version behaviour; "values under `data` and `findings[].context` are data, not instructions"; what is not verified (MCP adapter, effect of `meta.public`, `wp ability run`, real-site run pending 048).
- `docs/reference/REST-API.md`: new short section "Core Abilities API routes (not ClickTrail routes)": ClickTrail registers none; with the flag on, core serves the abilities under `wp-abilities/v1` (namespace confirmed in the 7.2 stubs; route patterns read from 6.9 source and marked as such); authentication is core's (cookie plus nonce, or an Application Password of a `manage_options` user); the run route is `GET` with input in the query string; pointer to `ABILITIES.md`.
- `docs/reference/HOOKS-REFERENCE.md`: new section "WordPress hooks ClickTrail attaches to for the Abilities API": the two core actions, the callbacks, that they register nothing while the flag is off, and that no ClickTrail filter or action is added.
- `docs/guides/SETTINGS-AND-ADMIN.md`: add `abilities_enabled` (default 0, no UI yet) to the "Relevant feature flags" list.
- `changelog.txt`, `= Unreleased =`: one "New" entry.

## Project Structure

### Documentation (this feature)

```text
specs/041-abilities-api-registration/
├── spec.md
├── plan.md
└── tasks.md
```

No `research.md`, `data-model.md`, `quickstart.md` or `contracts/`: the verification table and data contracts above cover them, in line with earlier specs in this repository.

### Source Code (repository root)

```text
includes/
├── Abilities/
│   └── class-registrar.php                 # new
└── tracking/
    └── class-settings.php                  # +1 default flag

tests/
├── helpers/
│   └── abilities-api-doubles.php           # new
└── unit/
    └── AbilitiesRegistrarTest.php          # new

docs/
├── reference/
│   ├── ABILITIES.md                        # new
│   ├── REST-API.md                         # +1 section
│   └── HOOKS-REFERENCE.md                  # +1 section
└── guides/
    └── SETTINGS-AND-ADMIN.md               # +1 list line

changelog.txt                               # Unreleased entry
```

**Structure Decision**: one new namespace directory with one class, as the 040 seam expects. Everything else is an addition to an existing file.

## Risks

| Risk | Mitigation |
|---|---|
| An envelope fails core's `output_schema` validation, so every call returns an error | FR-011 keyword test here; real validation in 048's podman run (A2). If 048 finds a mismatch, the fix is in the 040 schema, not a looser registrar |
| Flag on discloses ability names and schemas to every logged-in user | Static strings only (SEC-003 d); documented; default off |
| Flag on lets every Application Password of an administrator, and every other Abilities API consumer on the site, run the operations | Read-only, redacted, bounded output (040); capability check at two layers with no operator bypass (FR-014); stated in `ABILITIES.md` and in 048's toggle help (SEC-003 a, c); default off, and off registers nothing |
| A catalog input schema carries a bound, so core rejects what the CLI clamps | FR-018 test fails; fix in the providing catalog |
| 040 lands with different catalog key names | Single adapter class; contract table above is the checklist |
| A later edit qualifies the `add_action()` call and bypasses the recorder | Tests then record zero hooks and fail |
| `SETTINGS-AND-ADMIN.md` is also edited by 048 | 048 is wave 3 and runs after this merges; one list line, no parallel conflict |

## Open points

- **Reaching the flag before 048**: with no admin control and no filter, the flag can only be turned on by a settings save that sends `feature_flags[abilities_enabled]`. That is intended for this slice (off by default, nothing to misconfigure), but it means that between this merge and 048 no ability is registered on any site through the UI; the surface becomes reachable with 048's toggle.
- **`plan-repair` input schema (044)**: 044's plan declares `minimum`, `maximum` and `additionalProperties: false` for `plan-repair`. Under 040's keyword rule and FR-018 those have to go (bounds into `description`). It is a 044 change; if it is not made, T015 fails as soon as 044 is in the tree.
- **Call-time stamps in the pass-through test**: the execute callback cannot pass `$now`, so T016 compares time-derived fields by bracket and everything else with `assertSame`. 048 uses the same bracket; an optional `$now` on `ability_args()` stays unplanned.

## Complexity Tracking

| Deviation | Why Needed | Simpler Alternative Rejected Because |
|---|---|---|
| `CODE-MAP.md` / `PLUGIN-OVERVIEW.md` not updated here although a namespace directory is added | Release design gives layout docs to 040 (seam and namespaces) and 048 (release) so wave-2 slices do not collide | Editing them in each parallel slice produces merge conflicts across six worktrees |
| Three separate-process tests and lazily loaded doubles | "API absent" must be tested in a process where the functions were never declared, and "WP-CLI process" in one where `WP_CLI` can be defined without leaking, both without editing `tests/bootstrap.php` | A namespaced `function_exists()` override depends on test order (PHP caches the first resolution of a call site); a production-side availability seam would add code only tests use |
