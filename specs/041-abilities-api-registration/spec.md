# Feature Specification: Register read-only `clicktrail/*` abilities from the operations catalog

**Feature Branch**: `041-abilities-api-registration` (wave 2; branches from the merged 040 work)

**Created**: 2026-12-11

**Status**: Draft. Nothing is implemented. `includes/Services/` (spec 040) does not exist on `main` @ `5a77d42`, so every 040 class, method and file named here is the contract this slice expects, not code that was read. Names and signatures follow `specs/040-application-services/plan.md` ("Classes", "Operations", "Envelope contract") and `spec.md` there, as revised after the 2026-12-11 PM / PO / security review. Revised after that review; see "Review decisions" at the end.

**Input**: Release plan for agent readiness, slice 041: "Register read-only clicktrail/* abilities from the operations catalog". Depends on 040-application-services. Related slices: 042 (WP-CLI), 044 (repair planner provider), 048 (admin toggle, parity gate, real-WordPress evidence).

## Context

WordPress 6.9 added the Abilities API (`wp_register_ability()`, `wp_register_ability_category()`), a registry of named, schema-described operations that PHP callers, the core REST namespace `wp-abilities/v1` and agent tooling can discover and run. ClickTrail supports WordPress 6.5 and later, so the API may be absent.

Spec 040 delivers read-only application services and one operations catalog. This slice is a thin adapter: one class that, once an administrator has enabled abilities, turns each read-only catalog operation into one ability. With the feature flag off (the default) it registers nothing. It contains no business logic, no query, and no output shaping of its own.

What was checked, and where:

| Fact | Source |
|---|---|
| `wp_register_ability( string $name, array $args ): ?WP_Ability`, `@since 6.9.0`; must run on `wp_abilities_api_init`; returns `null` and calls `_doing_it_wrong()` on failure | `php-stubs/wordpress-stubs` v7.2.0 (the version in `composer.lock`), line 115611 |
| `wp_register_ability_category( string $slug, array $args )` on `wp_abilities_api_categories_init`; `label` and `description` required | same stubs, line 115867 |
| `required_capabilities` added in 7.2.0; `meta.public` added in 7.1.0; `meta.show_in_rest` defaults to `public`, else false | same stubs, `WP_Abilities_Registry::register()` docblock |
| On 6.9 an unknown top-level argument is not fatal but calls `_doing_it_wrong()` once per ability ("Property ... is not a valid property for ability ...") | WordPress 6.9 source, `class-wp-ability.php` constructor, read from the `6.9` branch of `WordPress/wordpress-develop` on 2026-12-11 |
| On 6.9 `permission_callback` is mandatory; `meta` is merged with defaults, so an extra `meta` key is kept silently; `meta.show_in_rest` must be a boolean | same file, `prepare_properties()` |
| On 6.9 `WP_Ability::execute()` validates input, then checks permission, then validates the return value against `output_schema`. A `WP_Error` returned by the permission callback triggers `_doing_it_wrong()` | same file, `execute()` |
| `wp_abilities_api_init` fires lazily, the first time the registry is requested after `init` has started; it is not tied to a fixed priority | 6.9 `class-wp-abilities-registry.php`, `get_instance()` |
| With `show_in_rest` true, the list and schema of an ability are readable by any user with the `read` capability; running it still goes through the permission callback. Read-only abilities run with `GET .../abilities/{name}/run` and an `input` query parameter | 6.9 `class-wp-rest-abilities-v1-list-controller.php`, `class-wp-rest-abilities-v1-run-controller.php` |

Not read from source for this spec, stated as long-standing WordPress behaviour: an Application Password (core since 5.6) authenticates a REST request as its user with all of that user's capabilities; it cannot be limited to one plugin or route.

Not verified by anyone in this release so far: behaviour on WordPress 7.0 and 7.1 (only the 6.9 source and the 7.2 stubs were read), what `meta.public` changes for clients beyond being the default for `show_in_rest`, any MCP adapter, and `wp ability run`. None of it has been run on a real site; 048 owns that evidence.

## User Scenarios & Testing

### User Story 1 - A site on WordPress 6.9 or later with abilities enabled exposes ClickTrail's read-only operations as abilities (Priority: P1)

Code running inside WordPress as an administrator (another plugin, an agent runtime) and, through core's REST routes, an authenticated administrator can find `clicktrail/get-status` and the other read-only operations in the abilities registry and run them, and gets exactly what `Services\Operations::run()` returns.

**Why this priority**: it is the slice. Without it there is nothing to gate or expose.

**Independent Test**: `tests/unit/AbilitiesRegistrarTest.php` with the Abilities API doubles and the flag stored as `1`: fire the two recorded hook callbacks and inspect what was registered.

**Acceptance Scenarios**:

1. **Given** the Abilities API functions exist, **When** `Registrar::register()` runs at plugin load, **Then** it attaches one callback to `wp_abilities_api_categories_init` and one to `wp_abilities_api_init`, reads no setting, and registers nothing yet.
2. **Given** `feature_flags.abilities_enabled` is `1` and those callbacks fire, **Then** category `clicktrail` is registered once, and one ability is registered for each read-only catalog operation that has an ability name and a callable; the set of names equals the ability names of the runnable operations in `docs/reference/agent-operations/core.json` (ten, `clicktrail/run-doctor` included).
3. **Given** a registered ability and a caller with the required capability, **When** its `execute_callback` is called with valid input, **Then** the return value is the array `Operations::run()` returns for the same operation id, input and access, with no field added, removed, renamed or reordered (identical apart from the call-time stamps, which the callback cannot pin).
4. **Given** `Operations::run()` returns a `WP_Error`, **Then** the callback returns that `WP_Error` unchanged.
5. **Given** every registered ability, **Then** `meta.annotations` is exactly `readonly: true`, `destructive: false`, `idempotent: true`.
6. **Given** a provider class such as `Repair_Operations` (044) is present and supplies a read-only operation `clicktrail/plan-repair`, **Then** it is registered with no change to the registrar.

---

### User Story 2 - A site on WordPress 6.5 to 6.8 keeps working (Priority: P1)

**Why this priority**: the plugin's minimum WordPress version does not change. A fatal error or a notice on 6.5 is a release blocker.

**Independent Test**: the same test class with the doubles switched to "API absent".

**Acceptance Scenarios**:

1. **Given** `wp_register_ability` does not exist, **When** `Registrar::register()` runs, **Then** it adds no hook, calls no Abilities API function, reads no setting, builds no catalog, and raises no error, warning or notice, whatever the flag holds.
2. **Given** only one of the two registration functions exists (a partial or older feature-plugin build), **Then** the registrar behaves as if the API were absent.

---

### User Story 3 - Only an administrator can run an ability (Priority: P1)

**Why this priority**: the abilities return operational data about the site. Once abilities are enabled, the capability gate is the only thing between that data and any caller that can reach the registry: core's REST routes, and any other plugin on the site that consumes the Abilities API.

**Independent Test**: call each ability's `permission_callback` with the capability stub off and on.

**Acceptance Scenarios**:

1. **Given** the current user lacks the operation's capability (`manage_options` unless the catalog says otherwise), **When** the `permission_callback` runs, **Then** it returns exactly `false` (not a `WP_Error`, so WordPress 6.9 does not log a `_doing_it_wrong()` for every refused call).
2. **Given** the capability is present, **Then** it returns exactly `true`.
3. **Given** the capability is absent and the `execute_callback` is called directly, bypassing core's permission step, **Then** the result is the `clicktrail_forbidden` `WP_Error` that `Services\Operations::run()` returns (040 FR-008), never data.
4. **Given** the process is a WP-CLI process (`WP_CLI` defined and true) and the current user lacks the capability (no `--user`, a `--user` without `manage_options`, `wp cron event run`, an MCP transport started through WP-CLI), **Then** scenarios 1 and 3 still hold: an ability never runs in 040's operator mode.

---

### User Story 4 - No `clicktrail/*` ability exists unless an administrator opts in (Priority: P1)

**Why this priority**: a new surface must be off by default, and "off" has to mean off for every consumer of the registry (core REST, an MCP adapter plugin, an AI-assistant plugin), not only for core's REST listing. The opt-in flag ships here; its settings-screen toggle ships in 048.

**Independent Test**: fire the hook callbacks with the flag off, then on.

**Acceptance Scenarios**:

1. **Given** a fresh install or an upgrade from 1.16.0, **Then** `feature_flags.abilities_enabled` is `0`.
2. **Given** the flag is `0` and both hooks fire, **Then** no category and no ability is registered, and the catalog is not built.
3. **Given** the flag is `1`, **Then** every ability is registered with `meta.show_in_rest === true` and `meta.public === false`, and the permission callback is the same as in User Story 3.
4. **Given** the flag is `1` and an admin settings save that does not send the flag, **Then** the flag stays `1` (existing partial-save behaviour of `Tracking\Settings::sanitize()`).

### Edge Cases

- `wp_abilities_api_init` fires before `clicutcl_init` (`init` priority 20): the hooks are added at plugin load through the 040 seam, so registration still happens. The callbacks must not need anything `clicutcl_init` sets up.
- The flag and the catalog are read inside the hook callbacks, never at plugin load: labels and descriptions are translated strings, and translating before `init` raises a core notice.
- The flag changes during a request after the registry was initialised: nothing is registered or unregistered in that request; the next request reflects the new value. This slice never calls `wp_unregister_ability()`.
- A catalog operation is skipped, not registered, when it is not `readonly`, is a reserved (planned) entry, has no ability name, has no callable, or its ability name is not `clicktrail/<lowercase letters, digits, dashes>`. The reserved names `plan-repair` (until 044 supplies it), `run-test` and `apply-repair` therefore never register from this slice.
- The composite `doctor` operation has the ability name `clicktrail/run-doctor` (040 catalog, all ten core operations carry both an ability name and a CLI path) and registers like any other read-only operation. The registrar has no rule for it.
- The same ability name supplied twice: the first wins; the second is not passed to WordPress (core would refuse it with a notice).
- `wp_register_ability()` returns `null`: the registrar continues with the next operation and does not retry or log.
- Input `null`: WordPress substitutes the schema's top-level `default`. Every registered `input_schema` therefore has `type: object` and a top-level `default`, including operations that take no input.
- The service throws: WordPress 6.9 does not catch exceptions from an ability callback. The callback returns a `WP_Error` with a fixed message and no exception text.
- An output that does not match `output_schema` becomes a core `WP_Error` for every call. The unit suite cannot run core's validator; see FR-011 and the assumption about 048.
- Running under WP-CLI: 040's operator mode (FR-010: `WP_CLI`, no current user, not cron) belongs to the `wp clicktrail` commands of 042. Abilities do not use it. An ability called inside a WP-CLI process (`wp eval`, an MCP STDIO transport, `wp cron event run`, `wp action-scheduler run`) passes only when the current user has the capability, so `wp --user=<administrator>` is needed there, and a `--user` restriction chosen by the operator is honoured.
- A pre-6.9 Abilities API feature plugin that defines the functions but fires differently named hooks: the callbacks are attached and never fire. No error; no abilities.

## Requirements

### Functional Requirements

- **FR-001**: `CLICUTCL\Abilities\Registrar::register()` MUST return without side effects unless both `wp_register_ability` and `wp_register_ability_category` exist.
- **FR-002**: When they exist, `register()` MUST add exactly one action on `wp_abilities_api_categories_init` and one on `wp_abilities_api_init`, and do nothing else at that point (no catalog build, no settings read, no translation call).
- **FR-003**: When the flag of FR-008 is on, the category callback MUST register category `clicktrail` with a `label` and a `description` and no other argument.
- **FR-004**: When the flag of FR-008 is on, the abilities callback MUST register one ability per catalog operation that is `readonly`, runnable (not reserved), has a callable and has a valid ability name, in catalog order, and MUST register nothing else. It MUST NOT contain a list of operation names.
- **FR-005**: Each ability MUST be registered with these arguments and no others: `label`, `description`, `category` (`clicktrail`), `input_schema`, `output_schema`, `execute_callback`, `permission_callback`, `meta` (`annotations`, `show_in_rest`, `public`).
- **FR-006**: `required_capabilities` MUST NOT be passed. Reason: it exists only from 7.2.0, and on 6.9 an unknown argument produces a `_doing_it_wrong()` notice per ability. The `permission_callback` is the single permission mechanism on every supported version.
- **FR-007**: `meta.annotations` MUST be `readonly: true`, `destructive: false`, `idempotent: true` for every ability this slice registers.
- **FR-008**: Both hook callbacks MUST read `Tracking\Settings::feature_enabled( 'abilities_enabled' )` and, when it is false, MUST register nothing (no category, no ability) and MUST NOT build the catalog. When it is true, every ability is registered with `meta.show_in_rest === true`. `meta.public` MUST be `false` for every ability whatever the flag holds: the flag does not set it, and no code path in this slice sets it to `true`.
- **FR-009**: `Tracking\Settings::defaults()` MUST gain `feature_flags.abilities_enabled` with default `0`. No other settings key, option, table, transient or cron event is added.
- **FR-010**: `input_schema` MUST be the catalog's schema with `type: object` and a top-level `default` (an empty object when the catalog gives none). The registrar MUST NOT add, remove or relax any bound the catalog declares.
- **FR-011**: `input_schema` and `output_schema` MUST use only keywords of WordPress's JSON Schema draft-4 subset (`type`, `properties`, `items`, `enum`, `required`, `default`, `minimum`, `maximum`, `minLength`, `maxLength`, `minItems`, `maxItems`, `format`, `additionalProperties`, `description`, `title`). A unit test MUST fail when a registered schema contains any other keyword.
- **FR-012**: `execute_callback` MUST return `Operations::run( $operation['id'], $input, $access )` unchanged: the array envelope or the `WP_Error`. `$access` is the non-operator `Services\Access` of FR-014. It MUST NOT call `to_array()` on the result, and MUST NOT add, remove, rename or reorder any field.
- **FR-013**: `execute_callback` MUST catch any `Throwable` from `Operations::run()` and return `WP_Error( 'clicktrail_ability_failed', <fixed translated message> )` without the exception message, class, file or trace.
- **FR-014**: `permission_callback` and `execute_callback` MUST use a `Services\Access` instance built in non-operator mode (`new Access( false )` with 040's constructor), never `Access::from_runtime()`, so that an ability always depends on `current_user_can( $capability )`, also inside a WP-CLI or cron process. `permission_callback` MUST return `true` when `$access->check( $operation['capability'] )` is `true` and `false` otherwise. `Access::check()` is an instance method (040 plan); it MUST NOT be called statically.
- **FR-015**: The registrar MUST expose a pure builder (`Registrar::ability_args( array $operation, bool $exposed ): array`) so the 048 parity test and this slice's tests can obtain the callbacks without the Abilities API. `$exposed` sets `meta.show_in_rest` and nothing else; the registrar passes `true`, because it registers only when the flag is on.
- **FR-016**: The slice MUST NOT register a REST route, an MCP server or adapter, a WP-CLI command, an admin screen or control, or any ability that is not read-only.
- **FR-017**: `docs/reference/ABILITIES.md` MUST list the abilities, the permission rule (including that abilities require a user with the capability under WP-CLI), the enable flag and its default, the version behaviour (absent below 6.9), the three exposure statements of SEC-003 (a) to (c), and MUST state that MCP adapter exposure, the effect of `meta.public`, and `wp ability run` are not verified.
- **FR-018**: No registered `input_schema` may contain `minimum`, `maximum`, `pattern` or `additionalProperties`. These are the keywords that would make core's validator reject input that `Operations::run()` clamps (numbers) or ignores (unknown keys), and that the WP-CLI surface passes through (040 FR-021, 042 FR-010). 040's plan forbids them in catalog input schemas and states bounds in `description`; a unit test here MUST fail when a registered input schema carries one, and the fix is in the providing catalog, not in the registrar (FR-010 forbids the registrar from stripping them).

### Security Requirements

- **SEC-001 (capability)**: Every ability is gated by a non-operator `Services\Access` with the catalog capability, `manage_options` by default, matching the existing AJAX handlers. The gate runs in the `permission_callback` and again inside `Operations::run()`, so a caller that skips core's permission step still gets a denial. 040's WP-CLI operator mode is never used by an ability (FR-014); a test MUST show that with `WP_CLI` defined and the capability absent the permission callback returns `false` and the execute callback returns `clicktrail_forbidden`.
- **SEC-002 (the flag does not grant permission)**: The flag decides whether abilities exist in the registry and are listed by core REST. No code path in this slice returns `true` from a permission callback because of the flag. With the flag off nothing is registered, so no in-process consumer of the Abilities API can list or run a `clicktrail/*` ability. With the flag on, every in-process consumer can, under its own exposure rules, which this release has not verified: an adapter that ignores `show_in_rest` or `public` is stopped only by the capability check.
- **SEC-003 (what enabling opens)**: `docs/reference/ABILITIES.md` MUST state all of the following, and 048's toggle help MUST repeat (a):
  - (a) With the flag on, any authenticated REST request by a user with `manage_options` can run every read-only operation through `wp-abilities/v1`. That includes every Application Password of every such user, also passwords created for unrelated integrations; an Application Password cannot be limited to ClickTrail.
  - (b) Read-only abilities run over `GET` with the input in an `input` query parameter, so input values (date ranges, integration keys, form ids, `include_order_id`) appear in URLs and therefore in web-server, proxy and CDN access logs. No ability takes a secret as input.
  - (c) The flag is a single switch: on registers the abilities for REST and for every other consumer of the Abilities API on the site (an MCP adapter plugin, an AI-assistant plugin). There is no "REST off, in-process on" mode in this release, and access then depends on the capability check alone.
  - (d) With the flag on, core lists each ability's name, label, description and schemas to any logged-in user with `read`. Labels, descriptions and schemas MUST therefore contain no site-specific value, option content, URL, identifier or secret; they are static strings from the catalog.
- **SEC-004 (redaction)**: The registrar never reads `Tracking\Settings::get()` beyond the one boolean flag, never calls `Queue`, `Dispatcher`, `Conversions_Query` or `$wpdb`, and never builds output. All output is the array `Operations::run()` returns, which the 040 services build through `Services\Redactor` from an allow-list (no credentials, endpoint URL reduced to host, no visitor, session or event ids, bounded error text).
- **SEC-005 (bounded queries)**: The registrar adds no query and no loop over stored rows. The hard limits are the services' (040 FR-018 to FR-021): `per_page` at most 100, `page` at most 500, attribution window at most 90 days and 5 000 rows walked, form list at most 100, each clamped inside `Operations::run()` whatever the caller sends; that is the single clamp and validation point, and the registered schemas declare no bound that would make core reject first (FR-018). The registrar MUST pass input to `Operations::run()` unmodified and MUST NOT offer any argument that lifts a limit. A test MUST show that `per_page: 5000` sent through an ability returns at most 100 rows and the warning `input.clamped`.
- **SEC-006 (no arbitrary execution)**: No ability accepts SQL, PHP, a callable name, a class name, a file path, an option name or a hook name as input. Input is limited to the typed fields in the catalog schema; the services ignore unknown keys (040 FR-021, FR-024).
- **SEC-007 (untrusted stored values)**: Stored attribution values (source, medium, campaign, landing path) originate from visitors, and form titles can be written by non-administrator roles. The registrar passes them through as string data inside the envelope and never interprets, formats, concatenates into a label or description, or uses them to choose a code path. Keeping site-authored text out of `findings[].message` is 040's rule (fixed message templates; a form title, if kept at all, only in `context.form_title` through `Redactor::text()`); this slice relies on it and does not rewrite messages. `docs/reference/ABILITIES.md` MUST tell consumers to treat every value under `data` and `findings[].context` as data, never as instructions.
- **SEC-008 (error text)**: An unexpected service failure surfaces as a fixed message (FR-013). Denials carry no detail about which capability is missing beyond what `Services\Access` already returns.
- **SEC-009 (no mutation)**: Executing any ability writes no option, row, transient, cron event or file, and performs no outbound HTTP request. This is a 040 guarantee; this slice adds a test that the registrar itself performs none.

### Backward Compatibility

- **BC-001**: WordPress 6.5 to 6.8: no hook added, no function called, no notice. Plugin behaviour is unchanged.
- **BC-002**: WordPress 6.9 and later with the flag off (the default): two hook callbacks are attached and register nothing. No `clicktrail` category or `clicktrail/*` ability exists in the registry; no REST response, admin screen or front-end output changes. The `wp clicktrail` commands (042) do not depend on the flag.
- **BC-003**: The new flag defaults to `0` on fresh installs and on upgrade; existing stored `feature_flags` are kept, and the new key is filled from defaults when read.
- **BC-004**: No existing class, hook, REST route, option name, table or test expectation changes. `Tracking\Settings::defaults()` gains one key.
- **BC-005**: PHP 8.1 remains the minimum. No new Composer or npm dependency.

### Non-Goals

- No admin toggle for the enable flag (048), and no filter to override it.
- No separate switch for REST listing: one flag turns the abilities on for REST and for in-process consumers together.
- No MCP server, MCP adapter dependency, or MCP-specific `meta` key. None appears in the 7.2 stubs; none is invented. `meta.public` is never set to `true`.
- No mutating ability: no requeue, purge, settings write, form connection, repair apply, or test run.
- No REST route of ClickTrail's own; `wp-abilities/v1` belongs to core.
- No WP-CLI command (042), no use of 040's WP-CLI operator mode, and no claim about `wp ability run`.
- No change to `clicutcl.php` or `includes/class-clicutcl-core.php`: the 040 seam already lists `CLICUTCL\Abilities\Registrar` by name.
- No custom `ability_class`, no use of `wp_unregister_ability()`, and no filter on core's ability hooks.
- No version bump, readme or `CODE-MAP.md` / `PLUGIN-OVERVIEW.md` edit (040 and 048 own those).

### Key Entities

- **Operation** (040, `Services\Operations`, FR-034): `id`, `ability`, `cli`, `label`, `description`, `schema`, `input_schema`, `output_schema`, `capability`, `readonly`, `callable`. The ten core operations each carry an ability name and a CLI path. Reserved names are listed as planned and cannot be run.
- **Ability**: the WordPress registration of one operation. Name `clicktrail/<verb-noun>`, category `clicktrail`.
- **Result envelope** (040; the array `Operations::run()` returns): `schema`, `generated_at`, `status`, `data`, `findings[]`, `evidence[]`, `warnings[]`, `truncated`.
- **Access** (040, `Services\Access`): instance; the registrar always builds it in non-operator mode.
- **Enable flag**: `clicutcl_tracking_v2` option, `feature_flags.abilities_enabled`, `0` or `1`.

## Success Criteria

- **SC-001**: `tests/unit/AbilitiesRegistrarTest.php` fails on the 040 base (class `CLICUTCL\Abilities\Registrar` missing) and passes with this slice.
- **SC-002**: With the API absent, the test records zero hooks, zero registration calls and zero PHP notices.
- **SC-003**: With the flag on, the registered ability names equal the runnable read-only ability names in every `docs/reference/agent-operations/*.json` snapshot present; ten from `core.json`.
- **SC-004**: 100% of registered abilities carry the three annotations of FR-007 and a `permission_callback` that returns `false` without the capability, also with `WP_CLI` defined.
- **SC-005**: With the flag at its default, zero categories and zero abilities are registered. With the flag on, no registered ability has `meta.public` true.
- **SC-006**: For each operation, the ability's execute result is the `Operations::run()` result for the same input and a non-operator `Access`.
- **SC-007**: `composer run phpcs`, `composer run phpstan`, `composer run test` and `npm run quality:ratchet` pass with no new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, baseline entry, `ignoreErrors` rule or skipped test.

## Assumptions

- 040 merges first and provides, as its plan states: `Services\Operations::all()` and `run( string $id, array $input, Access $access, ?int $now = null )` returning the array envelope or `WP_Error`; `Services\Access` (`__construct( bool $is_cli )`, instance `check()`); `Services\Surfaces::boot()` (called from `clicutcl.php` at plugin load, already naming `CLICUTCL\Abilities\Registrar`); and `docs/reference/agent-operations/core.json` with ten operations that each have an ability name, `clicktrail/run-doctor` among them. If 040 lands with different names, the plan is adjusted to 040, not the other way round.
- The review changes addressed to 040 land there: all ten operations carry both names; catalog input schemas use only `type`, `properties`, `enum`, `default`, `description`, `format`; FR-010 limits operator mode to WP-CLI with no user outside cron; finding messages are fixed templates. FR-018 and the WP-CLI test of SEC-001 make this slice fail visibly if the first three do not.
- `Operations::run()` enforces capability with the `Access` it is given, and the services enforce bounds and redaction (040 contract tests). This slice relies on that and tests only its own layer plus pass-through.
- WordPress 7.0 and 7.1 accept the same arguments as 6.9 and 7.2. Not checked.
- Core's own validation of real envelopes against the registered `output_schema`, the REST listing with the flag on, the empty registry with the flag off, and the lazy hook timing are confirmed on a real site by 048's podman check. Until then they are read from source, not observed.
- `docs/guides/SETTINGS-AND-ADMIN.md` lists the feature flags; this slice adds one line there for the new flag, and 048 documents the toggle.
- 048 names the flag `feature_flags.abilities_enabled` (admin field `delivery.advanced.abilities_enabled`) and asserts "no `clicktrail/*` ability registered while off; registered with `show_in_rest` true while on".

## Review decisions

Findings of the 2026-12-11 PM / PO / security review that were not applied as written, and why. Everything else was applied.

- **`Access::from_runtime()` in the execute callback (PM, blocker)**: the signature, return type and `to_array()` corrections are applied (FR-012). The `Access` argument is not `Access::from_runtime()` but a non-operator instance, because the security finding on 040 FR-010 requires that abilities always check `current_user_can()` and never take the WP-CLI operator path (FR-014). The two findings conflict on this one argument; the stricter one wins.
- **Exposure flag naming (PM, minor), option (b) rename to `abilities_public_exposure`**: rejected in favour of option (a), `meta.public` always `false`. What `public` changes for clients was not verified (only the 7.2 docblock was read), so this slice does not turn it on. The flag is renamed anyway, to `abilities_enabled`, by the PO finding below.
- **"Flag controls REST listing only, not in-process adapters" (security, minor, statement (c))**: not adopted in that wording, because the PO finding's preferred change is applied: with the flag off no ability is registered, so in-process adapters have nothing to list or run. SEC-003 (c) states the resulting behaviour instead: the flag is one switch for REST and in-process consumers, and with it on the capability check is the only gate. Statements (a) and (b) are applied as written.
- **Keeping registration with the flag off and only retitling User Story 4 (PO, major, the alternative)**: not taken; the preferred change is applied (FR-008, BC-002). Consequence accepted: there is no mode in which abilities are available to in-process callers but not listed over REST, and until 048 ships the toggle the abilities can be enabled only by a settings save that sends the flag.
- **Form titles in finding messages (security, major)**: a 040 change. Nothing in the registrar changes; SEC-007 now names the dependency and extends the "data, not instructions" documentation to `findings[].context`. No duplicate test is added here; 040's T018 owns it.
- Changes the findings assign to other specs (040, 042, 046, 047, 048) are not made here; the Assumptions list what this spec now expects from them.
