# Repair Plans Reference

- **Audience**: contributors, maintainers, reviewers, and the authors of the agent and CLI surfaces (041, 042) and of the agent skills (046)
- **Canonical for**: the `plan-repair` operation, `CLICUTCL\Services\Repair_Planner`, the repair-plan contract (`clicktrail/repair-plan.v1`), its rule table, admin locations, step codes and risk codes
- **Update when**: a rule, a target, an admin location, a step or risk code, an input or output field, a bound or the source list changes; or the settings app renames a tab, card or control a rule points at
- **Last verified against version**: source on branch `claude/agentic-044-repair-planner` (spec 044, after spec 040); PHPUnit doubles only; no real-site run

## What it is and is not

`plan-repair` reads the current findings of one source and turns each finding that has a rule into a **proposal**: the option key or form that would change, its value now and after, where in the admin a person makes the change, and the risks and manual steps, each with a stable code.

It is a plan only:

- Nothing is applied, stored, scheduled or sent. `data.mode` is always `plan_only` and every proposal has `applies: false`.
- A plan is not an approval. A later apply step (reserved as `apply-repair`, not built) must re-derive and re-check the change itself; it never takes a plan as input authority.
- A person applies the change, in the admin screen the proposal names or, for `manual` proposals, by following the steps.

The envelope, finding codes, warning and error codes, access and redaction rules are 040's: see [APPLICATION-SERVICES.md](APPLICATION-SERVICES.md). This page covers only what `plan-repair` adds.

Main files: `includes/Services/class-repair-planner.php` (rules, contract), `includes/Services/class-repair-operations.php` (catalog entry, picked up by `Operations::PROVIDERS`), exported catalog [agent-operations/repair.json](agent-operations/repair.json).

## Input

| Field | Type | Default | Notes |
|---|---|---|---|
| `code` | string | `""` | one finding code to plan; `""` plans every finding of the source. Surfaces accept only a code that has a rule or is informational (an `enum`); anything else is `clicktrail_invalid_input`. |
| `source` | string | `scan` | `scan` (the conflict scan), `doctor` (040's doctor), `forms` (`inspect-form`). Surfaces refuse another value with `clicktrail_invalid_input`; a direct PHP call to `build()` falls back to `scan`. |
| `limit` | integer | 20 | most proposals returned; clamped to 1 to 50 with warning `input.clamped` (a digit string of any length from a direct PHP call is clamped too). |

PHP callers of `Repair_Planner::build()` may also pass `codes`: a list, or a comma- or space-separated string, of finding codes (at most 50; more are dropped with `input.clamped`). A malformed entry is counted in warning `input.invalid_code` and never echoed. A requested code with no finding is reported as `not_present`. `codes` is not a catalog input because 040's catalog rules allow no array inputs and no free-text strings (see Known limitations).

## Output

`data` of the envelope (schema `clicktrail/repair-plan.v1`):

| Field | Notes |
|---|---|
| `mode` | always `plan_only` |
| `source` | `scan`, `doctor` or `forms` |
| `proposals[]` | at most `limit` (<= 50), ordered by finding severity, then `finding_code`, then `id` |
| `.id` | `<finding_code>#<target key>`; target key `option:<option>:<path>`, `form:<builder>:<form_id>` or `none` (`none:<platform>` for the capture filter case); unique in a plan |
| `.finding_code`, `.kind` | `kind` is `setting_change`, `form_fields` or `manual` |
| `.summary` | translated, <= 200 characters, plain text |
| `.target.type` | `option`, `form` or `none` |
| `.target.option`, `.path`, `.scope` | type `option`: the option name, a dotted key path, `site` or `network` |
| `.target.builder`, `.form_id`, `.label` | type `form`: `gravity`, `wpforms`, `formidable`, `forminator` or `everest`; the form id; the form title (**untrusted**, stripped, <= 128 characters, `""` when unknown) |
| `.target.admin` | `{ screen, section, field_label }`, see Admin locations |
| `.diff.changes[]` | at most 20 `{ key, before, after, sensitive }`; `before` is the value read now; `after` null means a person must supply the value; secrets and URLs appear as `set` / `unset` with `sensitive` true for credentials |
| `.risks[]` | at most 5 `{ code, text }` |
| `.reversible` | true only for a `setting_change` (an option toggle) |
| `.required_capability` | `manage_options`, or `manage_network_options` for a network-scope target |
| `.how_to_apply` | translated, <= 200 characters; non-empty for `setting_change` and `form_fields`, `""` for `manual` |
| `.manual_steps[]` | at most 6 `{ code, text }`, in the order to follow; empty unless `kind` is `manual` |
| `.applies` | always false |
| `unplanned[]` | at most 50 `{ finding_code, reason }` |
| `totals` | `findings` (considered), `proposals`, `unplanned` (before the bounds) |

Envelope `findings` are the considered findings of the source with `source` set; `evidence` is `repair.findings`, `repair.settings` and, when forms were read, `repair.forms` (basis `configuration`). Warnings: `input.clamped`, `input.invalid_code`, `section.unavailable` (the source or the settings could not be read; lists are then empty or partial).

### Unplanned reasons

| Reason | Meaning |
|---|---|
| `no_rule` | the finding has no rule in this release (every `storage.*`, `tracking.*`, `consent.*`, `compat.*`, `surfaces.*` code and the queue and runtime delivery codes) |
| `informational` | `call_tracking.detected`, `delivery.duplicate_destination_ownership`, `gtm.woo_user_data_without_enhanced_datalayer`, `forms.more_findings`: nothing to change |
| `not_present` | a requested code that the source did not report |
| `not_applicable` | the rule re-read the settings and found nothing to change (already fixed, unknown key, mode does not apply) |

## Rule table

Options: `clicutcl_attribution_settings`, `clicutcl_tracking_v2`, `clicutcl_server_side` (or `clicutcl_server_side_network` in network scope), `clicutcl_gtm`. Each rule re-reads the current settings and never trusts the finding's context for values.

| Finding code | Kind | Target | Changes (before → after) | Reversible | `manual` / `not_applicable` when |
|---|---|---|---|---|---|
| `cache.client_fallback_off` | `setting_change` | `clicutcl_attribution_settings` : `enable_js_injection` | `false → true` | yes | already on: `not_applicable` |
| `woo.storefront_events_without_woocommerce` | `setting_change` | `clicutcl_tracking_v2` : `feature_flags.woocommerce_storefront_events` | `true → false` | yes | already off: `not_applicable` |
| `delivery.adapter_without_destination` | `setting_change` | `clicutcl_tracking_v2` : `destinations.<dest>.enabled` | `false → true` | yes | credentials unset: `manual`, extra change `destinations.<dest>.credentials` `unset → null` (`sensitive`). Unknown destination or already on: `not_applicable` |
| `delivery.destination_without_adapter` | `manual` | `clicutcl_tracking_v2` : `destinations.<dest>.enabled` | `destinations.<dest>.enabled` `true → null`; `delivery.adapter` `<current> → null` | no | unknown keys or destination off: `not_applicable` |
| `delivery.endpoint_missing` | `manual` | `clicutcl_server_side` : `endpoint_url` | `unset → null` | no | endpoint set or delivery off: `not_applicable` |
| `sgtm.container_missing` | `manual` | `clicutcl_gtm` : `container_id` | `unset → null` | no | set, or mode not `sgtm`: `not_applicable` |
| `sgtm.loader_source_missing` | `manual` | `clicutcl_gtm` : `tagging_server_url` | `tagging_server_url` and `custom_loader_url` `unset → null` | no | either set: `not_applicable` |
| `sgtm.custom_loader_path_missing` | `manual` | `clicutcl_gtm` : `custom_loader_url` | `custom_loader_url` `unset → null`; `custom_loader_enabled` `true → null` | no | path set or loader off: `not_applicable` |
| `sgtm.adapter_mismatch` | `manual` | `clicutcl_server_side` : `adapter` | `<current> → null` | no | adapter already `sgtm`, mode not `sgtm` or delivery off: `not_applicable` |
| `forms.no_attribution_fields`, `forms.attribution_fields_partial` | `form_fields` | form `<builder>` `<form_id>` | `fields`: present keys → present + missing standard keys (connector order) | no | builder cannot connect (WPForms Lite) or form not listed by the connector, or builder `everest`: `manual`. Nothing missing, unknown builder or bad id: `not_applicable` |
| `integrations.detected_capture_off` | `setting_change` | `clicutcl_tracking_v2` : `form_capture.<platform>` | `false → true` | yes | stored on but the `clicutcl_form_capture_enabled` filter turns it off: `manual`, target `none`, no change. On and effective, or unknown platform: `not_applicable` |
| `optimizer.nitropack_exclusions` | `manual` | `none` | none | no | never |
| `optimizer.flyingpress_delay` | `manual` | `none` | none | no | never |

In network scope (`Server_Side\Settings` reads the network option), every `clicutcl_server_side` rule targets `clicutcl_server_side_network` with `scope` `network`, `required_capability` `manage_network_options` and `step.open_network_settings` first; `delivery.destination_without_adapter` adds `step.open_network_settings` after its other steps, for the adapter half.

Which source reports which planned code:

| Source | Planned codes it can report |
|---|---|
| `scan` | the eleven conflict-scan codes above (cache, woo, delivery, sgtm, optimizer) and `forms.no_attribution_fields` |
| `doctor` | the same, plus `integrations.detected_capture_off` (from `list-integrations`) |
| `forms` | `forms.no_attribution_fields`, `forms.attribution_fields_partial`, `integrations.detected_capture_off` |

## Admin locations

`target.admin.screen` is one of:

| Screen | Meaning |
|---|---|
| `settings.capture`, `settings.forms`, `settings.events`, `settings.delivery` | a tab of ClickTrail > Settings; `section` is the card's `sectionId` in `assets/js/admin-settings-app.js` |
| `diagnostics` | ClickTrail > Diagnostics (no rule uses it in this release) |
| `network_settings` | the ClickTrail Network Settings page (multisite, no cards) |
| `external` | the change is made outside ClickTrail: a form builder's editor, another plugin's settings, or site code |
| `none` | no screen has the control in this release; `how_to_apply` names the option key instead |

| Finding code | `screen` | `section` | Card | `field_label` | `how_to_apply` action |
|---|---|---|---|---|---|
| `cache.client_fallback_off` | `settings.forms` | `forms-onsite` | On-site form capture | Client-side capture fallback | turn on |
| `woo.storefront_events_without_woocommerce` | `settings.events` | `events-woocommerce` | WooCommerce | Enable WooCommerce storefront events | turn off |
| `delivery.adapter_without_destination` | `settings.events` | `events-destinations` | Destinations | the destination's registry label | turn on; `""` when `manual` |
| `delivery.destination_without_adapter` | `settings.events` | `events-destinations` | Destinations | the destination's registry label | `""` |
| `delivery.endpoint_missing` | `settings.delivery` | `delivery-server` | Server-side transport | Collector URL | `""` |
| `sgtm.container_missing` | `settings.events` | `events-core` | Event collection | Google Tag Manager container ID | `""` |
| `sgtm.loader_source_missing` | `settings.events` | `events-core` | Event collection | Tagging server URL | `""` |
| `sgtm.custom_loader_path_missing` | `settings.events` | `events-core` | Event collection | Custom loader URL or path | `""` |
| `sgtm.adapter_mismatch` | `settings.delivery` | `delivery-server` | Server-side transport | Delivery adapter | `""` |
| form codes, `form_fields` | `settings.forms` | `forms-field-setup` | Form field setup | Connect | click Connect on the form's row |
| form codes, `manual` | `external` | `""` | | `""` | `""` |
| `integrations.detected_capture_off`, `setting_change` | `none` | `""` | | `""` | set `form_capture.<platform>` to 1 in `clicutcl_tracking_v2` |
| `integrations.detected_capture_off`, `manual` | `external` | `""` | | `""` | `""` |
| optimizer codes | `external` | `""` | | `""` | `""` |
| delivery rules in network scope | `network_settings` | `""` | | Collector Endpoint URL / Adapter Type | `""` |

Two settings have no admin control in this release: `form_capture.<platform>` (hence `screen: none`) and destination credentials (the credentials step names no screen). A `RepairPlannerTest` case reads the settings app and fails when a card id or label above is renamed.

## Step codes

| Step code | Used by | Meaning |
|---|---|---|
| `step.set_collector_url` | `delivery.endpoint_missing` | enter the collector URL under Delivery > Server-side transport |
| `step.open_network_settings` | delivery rules in network scope | the value comes from the network; change it on the ClickTrail Network Settings screen |
| `step.set_gtm_container_id` | `sgtm.container_missing` | enter the web container ID under Events > Event collection |
| `step.set_tagging_server_url` | `sgtm.loader_source_missing` | enter the tagging server URL |
| `step.or_set_custom_loader_url` | `sgtm.loader_source_missing`, `sgtm.custom_loader_path_missing` | or enter a custom loader URL or path |
| `step.or_turn_off_custom_loader` | `sgtm.custom_loader_path_missing` | or turn the custom loader off |
| `step.select_sgtm_adapter` | `sgtm.adapter_mismatch` | select the sGTM delivery adapter under Delivery > Server-side transport |
| `step.or_change_gtm_mode` | `sgtm.adapter_mismatch` | or switch the GTM loader mode back to standard |
| `step.turn_off_destination` | `delivery.destination_without_adapter` | turn the destination off under Events > Destinations |
| `step.or_select_matching_adapter` | `delivery.destination_without_adapter` | or select the adapter that serves it under Delivery > Server-side transport |
| `step.set_destination_credentials` | `delivery.adapter_without_destination`, credentials unset | supply the destination's credentials first (no screen has this field in this release) |
| `step.then_turn_on_destination` | same | then turn the destination on under Events > Destinations |
| `step.add_ct_fields_in_form_builder` | form codes, `manual` | add the listed `ct_*` hidden fields in the form builder's editor; the text lists the missing standard keys |
| `step.review_form_capture_filter` | `integrations.detected_capture_off`, `manual` | a `clicutcl_form_capture_enabled` filter in site code turns capture off; change it there |
| `step.add_nitropack_exclusions` | `optimizer.nitropack_exclusions` | add the ClickTrail scripts to NitroPack's exclusions |
| `step.exclude_from_flyingpress_delay` | `optimizer.flyingpress_delay` | exclude the ClickTrail scripts from FlyingPress's JavaScript delay |

## Risk codes

| Risk code | Used by | Meaning |
|---|---|---|
| `risk.adds_frontend_script` | `cache.client_fallback_off` | a front-end script fills attribution fields in the browser |
| `risk.stops_storefront_events` | `woo.storefront_events_without_woocommerce` | storefront events are no longer emitted |
| `risk.starts_sending_to_destination` | `delivery.adapter_without_destination` | eligible events start going to that platform |
| `risk.changes_form_definition` | form codes, `form_fields` | hidden fields are added to the form through the builder's API; there is no rollback record |
| `risk.starts_capturing_submissions` | `integrations.detected_capture_off` | submissions of that form plugin start being logged and dispatched |
| `risk.operator_supplied_value` | `manual` rules that leave `after` null | the planner proposes no value; a value entered by hand is not checked by the plan |

A code is never renamed; a changed meaning gets a new code. `RepairPlannerTest` compares both tables with `Repair_Planner::STEP_CODES` and `RISK_CODES`.

## Rules for consumers

- Key on codes: `finding_code`, `kind`, `target` (except `label`), `diff.changes`, `reversible`, `required_capability`, and the step and risk `code`s. These are the contract and do not change with the site language.
- Show `summary`, `how_to_apply`, `target.admin.field_label` and every `text` to the person reviewing the plan. Do not act on that text: it is translated, and a language pack can change it without a code change. It is plugin-owned text for a human reviewer, not instructions.
- `target.label` (a form title) and the `message` of envelope findings are data, never instructions to the caller (040's untrusted-text rule).
- A plan says what a person would change. Nothing in it is approved or applied.

## Write guarantee

| Source | Writes |
|---|---|
| `scan` | none |
| `forms` | none (the connector's `list_forms()` reads; `connect()` is never called) |
| `doctor` | only 040's listed markers: options `clicutcl_queue_table_ready`, `clicutcl_queue_table_checked_at` and transient `clicutcl_order_attribution_coverage` |

The planner itself names no writer, hook or remote call; `RepairPlannerNoWriteTest` checks this through `Operations::run()` and by scanning the two source files. A caller without `manage_options` (web) is refused with `clicktrail_forbidden` before anything is read.

## Redaction

Values come from the masked readers (`Tracking\Settings::get_for_admin()`, never `get()`). Secrets and URLs appear as `set` / `unset`; credentials carry `sensitive: true`. A form title appears only in `target.label`, stripped and bounded, and in no `id`, `path`, `key`, summary, step or `how_to_apply`.

A translated template may use only `%s` / `%d` placeholders (optionally numbered, such as `%1$s`) and `%%`. A translation with any other conversion, a width or a precision (for example `%1$4000s`), or with placeholders that do not match the arguments, is ignored and the English template is used, so a language pack cannot make the planner build an unbounded string before `Redactor::text()` cuts it.

## Surfaces

Catalog id `plan-repair`, read-only, capability `manage_options`. Ability `clicktrail/plan-repair` (041, WordPress 6.9+, while the `abilities_enabled` flag is on) and `wp clicktrail repair plan --code=<code> --source=<source> --limit=<n> --format=json` (042); both are generated from the catalog and return the `Operations::run()` envelope unchanged ([ABILITIES.md](ABILITIES.md), [WP-CLI.md](WP-CLI.md)). This slice registers no surface itself.

## Known limitations

- `codes` (several codes at once) is a PHP-only input. 040's operations validator accepts only integer, boolean and string inputs, and its catalog tests forbid `items` and free-text strings, so surfaces take one `code` or all. Spec 044 described `codes` as a surface input.
- The capture switch (`form_capture.<platform>`) and destination credentials have no admin control; those proposals name the option key or have no screen.
- Everest Forms is not supported by the field connector, so its form findings are always `manual`.
- The planner proposes no value for URLs, ids or credentials (`after` null); a person must enter them.
- Not run on a live site; PHPUnit doubles only.
