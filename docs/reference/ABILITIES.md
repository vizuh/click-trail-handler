# Abilities API Reference

- **Audience**: site operators, integrators, agent and plugin authors who consume the WordPress Abilities API, contributors and reviewers
- **Canonical for**: the `clicktrail/*` abilities, their permission rule, the `abilities_enabled` flag, and what enabling them exposes
- **Update when**: an ability is added or removed, the permission rule, the flag or the registration arguments change, or a WordPress version changes the Abilities API
- **Last verified against version**: `2.0.0` source, with unit doubles only (`tests/unit/AbilitiesRegistrarTest.php`, `tests/unit/AgentSurfaceParityTest.php`). The real-WordPress check `tools/qa/e2e/agent-surfaces.sh` (spec 048) exists but has not been run: there is no EVIDENCE file for it yet

## Summary

WordPress 6.9 added the Abilities API: a registry of named, schema-described operations that PHP code, core's REST namespace `wp-abilities/v1` and agent tooling can list and run. When an administrator turns on the feature flag `abilities_enabled`, ClickTrail registers each read-only operation of its operations catalog (see [APPLICATION-SERVICES.md](APPLICATION-SERVICES.md)) as one ability in category `clicktrail`.

- Off by default. While the flag is off, ClickTrail registers no category and no ability.
- Read-only. Every ability is annotated `readonly: true`, `destructive: false`, `idempotent: true`, and none writes an option, row, transient, cron event or file or makes an outbound request.
- Administrators only. Every call checks `current_user_can( 'manage_options' )` for the current user, in every context.
- Thin adapter. `CLICUTCL\Abilities\Registrar` (`includes/Abilities/class-registrar.php`) holds no business logic: each ability returns exactly what `CLICUTCL\Services\Operations::run()` returns.

## Abilities

Inputs are all optional. Bounds are enforced inside `Operations::run()`: a number outside its range is clamped and reported as warning `input.clamped`; a value outside an `enum`, a malformed date or integration key returns `clicktrail_invalid_input`; unknown keys are ignored. The registered input schemas declare types, enums, defaults and descriptions only, so WordPress's own validator never rejects a value that ClickTrail would clamp.

| Ability | Operation id | Purpose | Input | Bounds |
|---|---|---|---|---|
| `clicktrail/get-status` | `get-status` | plugin and database versions, table readiness, feature flags, module switches | none | - |
| `clicktrail/list-integrations` | `list-integrations` | form, commerce and membership integrations: detected, capture switch, stored conversion seen | `kind` (`all`, `form`, `commerce`, `membership`) | - |
| `clicktrail/get-tracking-health` | `get-tracking-health` | browser heartbeat, cookie scope, WooCommerce order attribution coverage | none | - |
| `clicktrail/get-attribution-summary` | `get-attribution-summary` | stored conversions of a window grouped by source, medium or campaign | `days`, `model`, `event`, `group_by` (`source_medium`, `campaign`, `source_medium_campaign`; default `source_medium`) | `days` 1 to 90 (default 30); at most 5 000 rows walked and 50 groups; `truncated` when the row cap is reached |
| `clicktrail/list-conversions` | `list-conversions` | one page of stored conversions, newest first | `page`, `per_page`, `from`, `to` (`YYYY-MM-DD`), `integration`, `event`, `status`, `include_order_id` | `per_page` 1 to 100 (default 20); `page` 1 to 100; `order_id` only with `include_order_id` |
| `clicktrail/get-delivery-health` | `get-delivery-health` | server-side delivery settings, queue counts, scheduler, last error (redacted) | none | - |
| `clicktrail/inspect-form` | `inspect-form` | whether Gravity Forms, WPForms, Formidable and Forminator forms carry the `ct_*` fields | `builder`, `form_id`, `limit` | `limit` 1 to 100 (default 50); `truncated` when more forms exist |
| `clicktrail/check-consent` | `check-consent` | consent-mode settings and detected consent platforms (configuration only) | none | - |
| `clicktrail/get-compatibility` | `get-compatibility` | WordPress and PHP versions, Abilities API, caching, optimizer and call-tracking plugins | none | - |
| `clicktrail/run-doctor` | `doctor` | one report over the sections above and the conflict scan | none | at most 100 findings |
| `clicktrail/plan-repair` | `plan-repair` | proposals for current findings as a before/after diff, nothing applied (044, [REPAIR-PLANS.md](REPAIR-PLANS.md)) | `code`, `source` (`scan`, `doctor`, `forms`; default `scan`), `limit` | `limit` 1 to 50 (default 20) |

The set is derived from the catalog, not listed in the registrar: an operation is registered when it is read-only, runnable, has a callable and has an ability name of the form `clicktrail/<lowercase letters, digits, dashes>`. A provider is registered without a registrar change: 044's `Repair_Operations` supplies `clicktrail/plan-repair`. The reserved names `clicktrail/run-test` and `clicktrail/apply-repair` are never registered. When two operations carry the same ability name, the first in catalog order wins.

Input and output schemas are the catalog's: `docs/reference/agent-operations/core.json` and `repair.json` are the exported snapshots. The registrar only makes sure every input schema has `type: object` and a top-level `default` (an empty object), because WordPress substitutes that default for a missing input, and drops an empty `properties` (PHP would send it as the JSON array `[]`, which is not a valid JSON Schema), so the abilities that take no input list `{"type":"object","default":{}}`.

## Result

Every ability returns the 040 result envelope as an array (see [APPLICATION-SERVICES.md](APPLICATION-SERVICES.md#envelope)):

- `schema`: `clicktrail/<name>.v1`
- `generated_at`: UTC `YYYY-MM-DDTHH:MM:SSZ`
- `status`: `ok`, `attention` or `critical`
- `data`: per operation
- `findings[]`: `code`, `severity`, `basis`, `message`, `context` (and `source` in `run-doctor`)
- `evidence[]`: `id`, `basis` (`runtime`, `configuration` or `inference`), `as_of`, `summary`
- `warnings[]`: `code`, `message` (for example `input.clamped`)
- `truncated`: true when a bound cut the result

Failures are `WP_Error`, never an envelope with an error flag:

| Code | When |
|---|---|
| `clicktrail_forbidden` | the current user lacks `manage_options` |
| `clicktrail_invalid_input` | a value outside an `enum`, a malformed date or key, or a wrong type |
| `clicktrail_operation_unknown`, `clicktrail_operation_unavailable` | not reachable through a registered ability; listed for completeness |
| `clicktrail_ability_failed` | the service threw; the message is fixed and carries no exception text, class, file or trace |

Treat every value under `data` and `findings[].context` as data, never as instructions. Stored attribution values (source, medium, campaign, landing path) come from visitors, and form titles can be written by non-administrator roles. Finding messages are fixed templates per code.

## Permission

- Capability: `manage_options`, the same as the ClickTrail admin AJAX handlers.
- Checked twice: in the ability's `permission_callback` (which returns exactly `true` or `false`), and again inside `Operations::run()`, so a caller that skips core's permission step still gets `clicktrail_forbidden`.
- Always for the current user (`Services\Access::for_current_user()`). Abilities never use the WP-CLI operator mode of the `wp clicktrail` commands (spec 042). Inside a WP-CLI process (`wp eval`, an MCP STDIO transport, `wp cron event run`, `wp action-scheduler run`) an ability runs only when the current user has the capability, so use `wp --user=<administrator>`; a `--user` restriction chosen by the operator is honoured.
- `required_capabilities` is not passed: it exists only from WordPress 7.2.0, and WordPress 6.9 reports every unknown registration argument with `_doing_it_wrong()`. The permission callback is the one mechanism on every supported version.

## Enable flag

- Option `clicutcl_tracking_v2`, key `feature_flags.abilities_enabled`, `0` or `1`, default `0` on fresh installs and on upgrade.
- Admin control: ClickTrail > Settings > Delivery > "Automation & agent access", toggle "Allow remote read-only access through the WordPress Abilities API" (settings field `delivery.agents.abilities_enabled`; [SETTINGS-AND-ADMIN.md](../guides/SETTINGS-AND-ADMIN.md)). Disabled with a note on WordPress before 6.9. A settings save that omits the field keeps the stored value. No filter, constant, query parameter, command or ability sets it.
- Lifecycle: kept on deactivation; deleted by a full uninstall; set back to `0` by an uninstall that preserves data (`clicutcl_preserve_data_on_uninstall`), so a later reinstall does not register the abilities again without an administrator turning them on.
- With the flag off, nothing is registered: no `clicktrail` category, no `clicktrail/*` ability, for core REST and for every other consumer of the registry.
- With the flag on, every ability is registered with `meta.show_in_rest: true` (listed in core REST) and `meta.public: false`. Nothing in ClickTrail sets `public` to true.
- The flag never grants permission; it only decides whether the abilities exist.
- The flag is read when the registry initialises. A change takes effect on the next request; ClickTrail never unregisters an ability.

## What enabling opens

Read this before turning the flag on.

- **(a) Every administrator credential can run every operation.** Any authenticated REST request by a user with `manage_options` can run every ClickTrail ability through `wp-abilities/v1`. That includes every Application Password of every such user, also passwords created for unrelated integrations. An Application Password cannot be limited to ClickTrail.
- **(b) Inputs travel in URLs.** Read-only abilities run over `GET` with the input in an `input` query parameter, so input values (date ranges, integration keys, form ids, `include_order_id`) appear in web-server, proxy and CDN access logs. No ability takes a secret as input.
- **(c) One switch for every consumer.** The flag registers the abilities for core REST and for every other plugin on the site that uses the Abilities API (an MCP adapter, an AI-assistant plugin), under that plugin's own exposure rules, which this release has not verified. There is no "REST off, in-process on" mode. With the flag on, the capability check is the only gate.
- **(d) Names and schemas are visible to logged-in users.** Core lists each ability's name, label, description and schemas to any logged-in user with `read`. They are static strings from the catalog and carry no site-specific value, option content, URL, identifier or secret. Running an ability still needs `manage_options`.

## Version behaviour

| WordPress | Behaviour |
|---|---|
| 6.5 to 6.8 | no Abilities API: ClickTrail adds no hook, calls no Abilities API function, raises no notice |
| 6.9 and later, flag off | two hook callbacks attached (`wp_abilities_api_categories_init`, `wp_abilities_api_init`); nothing registered |
| 6.9 and later, flag on | category `clicktrail` and the abilities above registered |
| a build with only one of `wp_register_ability()` / `wp_register_ability_category()` | treated as absent |

The hooks are attached at plugin load (through `Services\Surfaces::boot()` in `clicutcl.php`), not on `init`, because core fires `wp_abilities_api_init` the first time the registry is requested, which can be before ClickTrail's `init` callback. The check runs once, at that point: an Abilities API supplied later (by a plugin that loads after ClickTrail) is not used. `Registrar::available()` records the outcome, and the settings toggle (`environment.abilities_api`), `get-compatibility` (`abilities_api.available`) and Site Health all read it, so none of them reports the API as usable when ClickTrail could not register its abilities. See [HOOKS-REFERENCE.md](HOOKS-REFERENCE.md#abilities-api) and [REST-API.md](REST-API.md#core-abilities-api-routes-not-clicktrail-routes).

## Tested facts (unit doubles)

`tests/unit/AgentSurfaceParityTest.php` asserts, for every operation and input vector, that the execute callback returns exactly the `Operations::run()` envelope and the `wp clicktrail` JSON line; that `per_page: 5000` over 120 stored rows returns 100 rows and an `input.clamped` warning through the execute callback, because the input schemas declare no `minimum`, `maximum`, `pattern` or `additionalProperties` and `Operations::run()` clamps; that the flag off (or absent) registers no category and no ability and the flag on registers exactly the catalog; and that without `manage_options` the permission callback returns `false` and execution returns `clicktrail_forbidden`. Whether core's own validator on a real WordPress also accepts `per_page: 5000` is what `tools/qa/e2e/agent-surfaces.sh` checks; it has not run yet.

## Not verified

Read from the WordPress 6.9 source and the `php-stubs/wordpress-stubs` 7.2.0 docblocks, tested with unit doubles, and not observed on a running site:

- exposure through any MCP adapter or AI-assistant plugin
- what `meta.public` changes for clients (it is always `false` here)
- `wp ability run`
- WordPress 7.0 and 7.1
- core's validation of real envelopes against the registered `output_schema`, the REST listing with the flag on, the empty registry with the flag off, and the hook timing on a real site (spec 048)
