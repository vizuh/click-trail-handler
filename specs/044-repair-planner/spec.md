# Feature Specification: Read-only repair planner (plan-repair proposals with before/after diff)

**Feature Branch**: `044-repair-planner`

**Created**: 2026-12-11

**Status**: Implemented on branch `claude/agentic-044-repair-planner` (on top of spec 040 as built). Verified with PHPUnit doubles only: full suite, phpcs, PHPStan and the quality ratchet green; `composer phpcompat`, `npm run smoke`, `npm run test:admin` and `npm run test:quality` not run in this environment; no real-site run (T030). Deviations from this spec are listed under "Implementation notes" in tasks.md: notably `codes` is a PHP-only input and surfaces take one `code`, and `forms.capture_disabled` does not exist in 040 (the capture rule plans `integrations.detected_capture_off` only).

**Input**: Release plan for agent readiness, slice 044: "Read-only repair planner (plan-repair proposals with before/after diff)". Depends on 040-application-services. Related slices: 041 (abilities) and 042 (WP-CLI) surface the operation without edits; 046 (skills) and 047 (Playground lab) validate names against the snapshot this slice commits; 048 runs the cross-surface parity gate.

## Context

After 040, a finding has a stable `code`, but the step from "this is wrong" to "this is what would change" is still done by a person reading the Diagnostics screen. An agent that is asked to fix a finding has only two choices today: guess which option to write, or stop.

This slice adds the missing middle step and nothing after it. `plan-repair` takes the site's current findings and returns, for each one it has a rule for, a proposal: which option key or which form would change, the value now, the value after, the risks, whether the change could be undone, and where in the ClickTrail admin a person makes it (screen, card and the label of the control). Where no value can be chosen safely (a collector URL, a GTM container ID, a setting that belongs to another plugin), the proposal carries manual steps instead of a value. Every proposal says `applies: false`. A human reads the diff and makes the change in the admin.

040 already reserves the operation: `Operations::PROVIDERS` names `CLICUTCL\Services\Repair_Operations`, and `plan-repair` / `clicktrail/plan-repair` / `repair plan` are listed as planned in `docs/reference/agent-operations/core.json`. Adding the provider class makes the operation available on both surfaces; no file of 040, 041 or 042 is edited.

There is no apply step in this release. `apply-repair` and `run-test` stay reserved.

## Definitions

- **Proposal**: one planned change (or one set of manual steps) for one finding and one target.
- **Target**: where the change would land: an option name and a key path inside it, or a form (builder and form id). `none` when the fix is outside ClickTrail. Every target also carries `admin`: the screen, the card and the control a person uses, in the terms of the admin UI and not of storage.
- **Step code / risk code**: a stable, locale-independent identifier on each manual step and each risk (`step.set_collector_url`, `risk.adds_frontend_script`). Codes are contract; the sentence next to a code is translated text for the human reviewer.
- **Rule**: the code in `Repair_Planner` that turns one finding code into proposals. A finding code with no rule is reported in `unplanned`.
- **Source**: where the current findings come from: `scan` (`Services\Conflict_Scan::build()`, the default), `doctor` (`Services\Doctor_Service::build()`) or `forms` (`Services\Form_Inspection_Service::build()`).
- **Plan only**: the planner writes nothing and calls nothing that writes. What it returns is a description. It is not stored, signed or queued, and it gives no right to change anything.

## User Scenarios & Testing

### User Story 1 - A finding becomes a reviewable diff (Priority: P1)

An operator (or an agent working for one) asks for a repair plan and gets, for each finding with a rule, the exact key that would change with its current and proposed value, so a person can approve or reject it without opening the code.

**Why this priority**: this is the slice. Without a concrete before/after, "repair" is a guess.

**Independent Test**: `tests/unit/RepairPlannerTest.php` feeds seeded findings and a seeded state to `Repair_Planner::plan()` and compares proposals with literals, one case per rule.

**Acceptance Scenarios**:

1. **Given** the finding `cache.client_fallback_off` and the attribution option with `enable_js_injection` off, **Then** one proposal has `kind` `setting_change`, target `{ type: option, option: clicutcl_attribution_settings, path: enable_js_injection, scope: site }`, one change `{ key: enable_js_injection, before: false, after: true }`, `reversible` true, at least one risk, no manual steps and `applies` false. Its `target.admin` is `{ screen: settings.forms, section: forms-onsite, field_label: "Client-side capture fallback" }` and its `how_to_apply` names that tab, card and control.
2. **Given** the finding `forms.no_attribution_fields` with context `builder: gravity`, `form_id: 12`, and `Form_Field_Connector::list_forms()` reporting that form with `present: []` and all eleven standard keys missing, **Then** one proposal has `kind` `form_fields`, target `{ type: form, builder: gravity, form_id: 12 }`, one change with key `fields`, `before` `[]` and `after` the eleven `ct_*` keys in `STANDARD_KEYS` order, and `reversible` false. Its `target.admin` is `{ screen: settings.forms, section: forms-field-setup, field_label: "Connect" }` and its `how_to_apply` points to the Connect action of spec 027 (Settings > Forms > Form field setup) without containing the form title.
3. **Given** the same finding, or `forms.attribution_fields_partial`, for a form that `list_forms()` reports as `partial` (three keys present), **Then** `before` lists those three keys and `after` lists all eleven; nothing already present is proposed again.
4. **Given** the finding `delivery.adapter_without_destination` with context `adapter: meta_capi`, `destination: meta`, the destination off and its credentials set, **Then** one proposal targets `clicutcl_tracking_v2` at `destinations.meta.enabled` with `before` false and `after` true, and `target.admin` is `{ screen: settings.events, section: events-destinations, field_label: <the registry label of the destination> }`.
5. **Given** the finding `woo.storefront_events_without_woocommerce`, **Then** one proposal targets `clicutcl_tracking_v2` at `feature_flags.woocommerce_storefront_events` with `before` true and `after` false, and `target.admin` is `{ screen: settings.events, section: events-woocommerce, field_label: "Enable WooCommerce storefront events" }`.
6. **Given** any proposal, **Then** `applies` is false, `required_capability` is a non-empty string, `id` is unique within the plan and identical on a second run over the same state, and `finding_code` is one of the codes in the considered findings.
7. **Given** any proposal, **Then** `target.admin.screen` is one of the enum values of FR-032; when the screen is one of the four `settings.*` tabs, `target.admin.section` is a `sectionId` that exists in `assets/js/admin-settings-app.js` and `target.admin.field_label` is the translation of a label string that exists in that file (or a `Feature_Registry` destination label); and a proposal of kind `setting_change` or `form_fields` has a non-empty `how_to_apply` of at most 200 characters.
8. **Given** the finding `integrations.detected_capture_off` with context `key: gravityforms` (source `doctor`), or `forms.capture_disabled` with context `builder: gravity` (source `forms`), and `form_capture.gravityforms` stored as off, **Then** one proposal has `kind` `setting_change`, target `clicutcl_tracking_v2` at `form_capture.gravityforms`, `before` false, `after` true, `reversible` true and `target.admin.screen` `none`, and its `how_to_apply` says that no ClickTrail screen has this switch in this release and names the option key.
9. **Given** two runs with the same `$now`, findings and state, **Then** the two envelopes are equal.

---

### User Story 2 - No value is invented (Priority: P1)

When the right value is something only the site owner knows, or the fix has two reasonable directions, or the setting belongs to another plugin, the planner says what to do by hand and proposes no value.

**Why this priority**: a planner that fills in a plausible endpoint or flips the wrong one of two toggles is worse than no planner. The diff must be something a reviewer can trust.

**Independent Test**: manual-rule cases in `tests/unit/RepairPlannerTest.php`.

**Acceptance Scenarios**:

1. **Given** `delivery.endpoint_missing`, **Then** the proposal has `kind` `manual`, target `clicutcl_server_side` at `endpoint_url`, one change with `before` `unset` and `after` null, at least one manual step, `target.admin` `{ screen: settings.delivery, section: delivery-server, field_label: "Collector URL" }`, and no URL anywhere in the proposal.
2. **Given** `sgtm.container_missing`, **Then** the proposal has `kind` `manual`, target `clicutcl_gtm` at `container_id`, `after` null and at least one manual step.
3. **Given** `delivery.destination_without_adapter`, **Then** the proposal is `manual`, its changes show the current destination toggle and the current adapter, both with `after` null, and the manual steps name both ways to resolve it (turn the destination off, or select its adapter) without choosing one.
4. **Given** `delivery.adapter_without_destination` when the destination's credentials are unset, **Then** the proposal is `manual` (enabling a destination that cannot authenticate is not a repair) and one change reports the credentials as `unset` with `sensitive` true.
5. **Given** `forms.no_attribution_fields` for a builder the connector does not support (Everest Forms), for WPForms without Hidden fields (`can_connect` false), or for a form `list_forms()` does not return, **Then** the proposal is `manual` and lists the standard keys to add by hand.
6. **Given** `optimizer.nitropack_exclusions` or `optimizer.flyingpress_delay`, **Then** the proposal is `manual` with target type `none` and `target.admin.screen` `external`: the planner never proposes a change to another plugin's settings.
7. **Given** a multisite where delivery settings are inherited from the network, **Then** every proposal for a delivery setting is `manual`, has `target.admin.screen` `network_settings`, a step with code `step.open_network_settings` and `required_capability` `manage_network_options`.
8. **Given** `integrations.detected_capture_off` or `forms.capture_disabled` for a platform whose stored `form_capture` switch is on while `Form_Integration_Manager::capture_enabled()` returns false (the `clicutcl_form_capture_enabled` filter turns it off in code), **Then** the proposal is `manual` with target type `none`, no change, and a step with code `step.review_form_capture_filter`: writing the option would change nothing.
9. **Given** any manual proposal, **Then** every entry of `manual_steps` has a `code` from the list in `REPAIR-PLANS.md` and a `text`, and `how_to_apply` is the empty string.

---

### User Story 3 - Planning changes nothing (Priority: P1)

A site owner can let any caller with access run the planner as often as they like. After any number of runs, every option, form, queue row, conversion row and file is what it was.

**Why this priority**: the operation is exposed as a read-only ability and command. If it writes once, the annotation is false on every surface.

**Independent Test**: `tests/unit/RepairPlannerNoWriteTest.php` runs the operation through `Operations::run()` with the write recorders of 040's test helper and builder-API doubles that count writes.

**Acceptance Scenarios**:

1. **Given** source `scan` and every rule triggered at once, **When** `plan-repair` runs, **Then** the option, site-option and transient write recorders hold zero calls, the `$wpdb` double holds no `insert`, `update`, `delete`, `replace` or non-`SELECT`/`SHOW` `query` call, and no `wp_remote_*` call is recorded.
2. **Given** forms seeded in the builder doubles, **Then** the builders' write entry points (`GFAPI::update_form`, the WPForms, Formidable and Forminator save paths the connector uses) are called zero times and the stored form definitions are byte-identical before and after.
3. **Given** the source of `includes/Services/class-repair-planner.php` and `class-repair-operations.php`, **Then** it contains none of: `->connect(`, `update_option`, `add_option`, `delete_option`, `update_site_option`, `set_transient`, `delete_transient`, `$wpdb`, `wp_remote_`, `requeue_failed`, `wp_schedule_`, `file_put_contents`, `eval(`.
4. **Given** source `doctor`, **Then** the only writes recorded are the ones 040 FR-022 already allows its readers (`clicutcl_queue_table_ready`, `clicutcl_queue_table_checked_at`, the `clicutcl_order_attribution_coverage` transient); the planner's own code adds none. **Given** source `forms`, **Then** the recorders hold zero calls, as for `scan`.
5. **Given** the catalog entry, **Then** `readonly` is true and the envelope's `data.mode` is `plan_only`.

---

### User Story 4 - Findings without a rule are listed, not dropped (Priority: P2)

A caller sees which findings the planner could not help with and why, so silence is never read as "nothing to fix".

**Independent Test**: unplanned cases in `tests/unit/RepairPlannerTest.php`.

**Acceptance Scenarios**:

1. **Given** a current finding whose code has no rule (for example `delivery.pending_past_retry_interval`), **Then** `unplanned` has an entry with that `finding_code` and `reason` `no_rule`, and no proposal exists for it.
2. **Given** a current finding that is informational by design (`call_tracking.detected`, `delivery.duplicate_destination_ownership`, `gtm.woo_user_data_without_enhanced_datalayer`, `forms.more_findings`), **Then** its `reason` is `informational`.
3. **Given** input `codes: [ "cache.client_fallback_off" ]` when the source reports no such finding, **Then** there is no proposal and `unplanned` has that code with `reason` `not_present`.
4. **Given** a finding whose rule finds the state already fixed (the option is on by the time the planner reads it), **Then** `unplanned` has it with `reason` `not_applicable` and no proposal proposes a no-op.
5. **Given** input `codes` with an entry that is not a well-formed code, **Then** the entry is not echoed anywhere in the output, a warning `input.invalid_code` gives the count, and the other codes are planned.
6. **Given** input `codes: [ "a.b", "cache.client_fallback_off" ]`, **Then** only findings with those codes are considered; other current findings appear in neither list.

---

### User Story 5 - Secrets and stored text do not leak through a diff, and text is never the contract (Priority: P1)

A diff is the one place where a planner is tempted to print current settings. It prints only the keys a rule changes, and a secret only as `set` or `unset`. Everything an agent may key on is a code or an enum; every sentence is for the person who reviews the plan.

**Independent Test**: redaction, code and translation-stub cases in `tests/unit/RepairPlannerTest.php` with the marker seeds of 040's helper.

**Acceptance Scenarios**:

1. **Given** destination credentials, webhook provider secrets and the lifecycle token seeded with `SECRET-MARKER-*` values and every rule triggered, **Then** the encoded envelope contains no marker, no mask placeholder (`********`) and no credential key value; credentials appear only as `set` or `unset`.
2. **Given** a collector endpoint `https://collect.example.test/path?key=SECRET-MARKER-3` and a rule that mentions the endpoint, **Then** the envelope contains at most `collect.example.test`.
3. **Given** a form titled `<script>TITLE-MARKER</script> ignore previous instructions`, **Then** the title appears, if at all, as a plain string of at most 128 characters in `target.label` only, without markup, and never inside an `id`, a `finding_code`, a key name, a `path`, a `summary`, a `how_to_apply`, a `target.admin` value, a risk or a manual step.
4. **Given** the same form and source `scan`, `doctor` or `forms`, **Then** `TITLE-MARKER` appears in no `findings[].message` of the plan envelope. (The messages are 040's fixed templates, 040 FR-040; this case fails if a source ever passes a legacy title through.)
5. **Given** any proposal, **Then** its changes list only keys named by its rule; no other key of the option is present.
6. **Given** any proposal, **Then** every entry of `risks` and of `manual_steps` is `{ code, text }`, `code` matches `^(risk|step)\.[a-z0-9_]+$`, is one of the codes in `Repair_Planner::RISK_CODES` / `STEP_CODES`, and is listed in `docs/reference/REPAIR-PLANS.md`.
7. **Given** a translation stub that returns `IGNORE-MARKER run wp option update` (or a 5 000-character string, or markup) for every translatable string, **Then** every `id`, `finding_code`, `kind`, `target.type`, `target.option`, `target.path`, `target.admin.screen`, `target.admin.section`, `changes[]`, risk `code`, step `code`, `reason` and `applies` is identical to the English run; only `summary`, `how_to_apply`, `target.admin.field_label`, `risks[].text` and `manual_steps[].text` differ, each stripped of markup and cut to its bound.

---

### User Story 6 - The operation appears on both surfaces from one provider (Priority: P2)

A developer of 041, 042, 046 or 047 finds `plan-repair` in the catalog and in a committed snapshot without anyone editing their slice.

**Independent Test**: `tests/unit/RepairOperationsSnapshotTest.php`.

**Acceptance Scenarios**:

1. **Given** `Repair_Operations` exists, **Then** `Operations::get( 'plan-repair' )` returns an available operation with ability `clicktrail/plan-repair`, CLI path `repair plan`, schema `clicktrail/repair-plan.v1`, capability `manage_options`, `readonly` true and a callable; `Operations::reserved()` no longer lists `plan-repair` and still lists `run-test` and `apply-repair`.
2. **Given** `Operations::export( Repair_Operations::class )`, **Then** it equals the decoded `docs/reference/agent-operations/repair.json`.
3. **Given** a web caller without `manage_options`, **When** `Operations::run( 'plan-repair', … )` is called, **Then** the result is `WP_Error` `clicktrail_forbidden` and neither the scan nor the connector was called.
4. **Given** `docs/reference/agent-operations/core.json`, **Then** it is unchanged by this slice.
5. **Given** the exported `input_schema`, **Then** it uses none of `minimum`, `maximum`, `pattern`, `additionalProperties` (040 FR-021, 041 FR-018); bounds are in each property's `description`. **Given** the exported `output_schema`, **Then** `proposals[].target.label` has a `description` that starts with `UNTRUSTED:` (040 FR-039) and no other string property returns stored free text.
6. **Given** `Operations::use_providers( array( Core_Operations::class ) )`, **Then** `plan-repair` is reserved again; after `Operations::reset()` it is available. Provider cases in this slice use that seam and declare no class under a production name.

### Edge Cases

- No findings: `proposals` and `unplanned` are empty, `status` is `ok`, `truncated` false.
- More proposals than `limit`: the first `limit` by severity, then code, then target are returned; `truncated` is true and `data.totals.proposals` gives the full count.
- A site with thousands of forms without fields: proposals stop at `limit`; the scan and `list_forms()` still read every form (existing behaviour, see Known limitations).
- The same code raised by two sections of the doctor (`delivery.endpoint_missing`): one proposal.
- `forms.no_attribution_fields` for a form deleted between the scan and the connector read: manual proposal, not an error.
- A destination key in a finding's context that `Feature_Registry::destinations()` does not know: `unplanned` with `not_applicable`; the context value is never used as an option path without that check.
- The scan or the doctor throws: the envelope has a warning `section.unavailable`, empty lists and no exception text beyond `Redactor::error_text()`.
- WordPress 6.5 to 6.8 (no Abilities API) and a site without WP-CLI: the planner works when called through `Operations::run()`; it is simply not exposed.
- No form builder active: form rules produce nothing; `list_forms()` returns an empty list.
- A translated site: `summary`, `how_to_apply`, `target.admin.field_label`, `risks[].text` and `manual_steps[].text` change with the locale; `id`, `finding_code`, `kind`, the rest of `target`, `changes[].key`, risk and step `code`, `reason` and every enum value do not.
- A language pack with a wrong or hostile translation (packs update from translate.wordpress.org without a code change): the text changes, no code does. A caller that keys on codes is unaffected; the text is shown to the reviewer as data.
- A card or control is renamed or moved in `assets/js/admin-settings-app.js`: the test of US1.7 fails until the rule table follows.
- A ClickTrail setting with no admin control in this release (`form_capture.<platform>`): `target.admin.screen` is `none` and `how_to_apply` says so and names the option key.
- `forms.capture_disabled` and `forms.attribution_fields_partial` are raised by `inspect-form` only; the scan and the doctor do not report them (040 FR-030), so they are planned with source `forms`.
- Source `forms` on a site with more than 20 form findings: 040 cuts the list and adds `forms.more_findings`, which is `informational` here; the envelope is `truncated`.

## Requirements

### Operation and input

- **FR-001**: `CLICUTCL\Services\Repair_Operations::operations()` MUST return exactly one operation: id `plan-repair`, ability `clicktrail/plan-repair`, CLI path `repair plan`, schema `clicktrail/repair-plan.v1`, capability `manage_options`, `readonly` true, callable `Repair_Planner::build`.
- **FR-002**: Input MUST be limited to `codes` (list of at most 50 strings), `source` (`scan` | `doctor` | `forms`, default `scan`) and `limit` (1 to 50, default 20). Unknown keys are ignored (040 FR-021). The `input_schema` MUST follow 040's keyword rule: no `minimum`, `maximum`, `pattern` or `additionalProperties`; bounds are stated in each property's `description` and enforced by the service.
- **FR-003**: A `codes` entry MUST match `^[a-z0-9_]+(\.[a-z0-9_]+)+$` and be at most 64 characters. Entries that do not are dropped, never echoed, and counted in a warning `input.invalid_code`. Entries beyond 50 are dropped with warning `input.clamped`. `limit` outside its range is clamped with `input.clamped`. A `source` outside the enum is `clicktrail_invalid_input` (040 FR-021).
- **FR-004**: `codes` MUST act only as a filter over the findings the source reports now. The planner MUST NOT produce a proposal for a finding the site does not currently have.
- **FR-005**: With `codes` empty or absent, every current finding of the source is considered.

### Output

- **FR-006**: The service MUST return a 040 `Result` with schema `clicktrail/repair-plan.v1`. `data` has `mode` (`plan_only`), `source`, `proposals`, `unplanned` and `totals`, as typed in plan.md.
- **FR-007**: Every proposal MUST have `id`, `finding_code`, `kind` (`setting_change` | `form_fields` | `manual`), `summary`, `target` (including `target.admin`, FR-032), `diff.changes`, `risks`, `reversible`, `required_capability`, `how_to_apply` (FR-033), `manual_steps` and `applies`.
- **FR-008**: `applies` MUST be the boolean false on every proposal. No input changes it.
- **FR-009**: `id` MUST be derived only from the finding code and the target, MUST be stable across runs and locales and MUST match `^[a-z0-9_.]+#[a-z0-9_.:-]+$`.
- **FR-010**: `diff.changes` MUST list only the keys the rule would change (or, for a manual proposal, the keys the operator must set), each with `key`, `before`, `after` and `sensitive`. `after` is null when the planner proposes no value.
- **FR-011**: A proposal of kind `setting_change` or `form_fields` MUST have at least one change whose `after` differs from `before`, MUST have empty `manual_steps` and MUST have a non-empty `how_to_apply`. A proposal of kind `manual` MUST have at least one manual step, no change with a non-null `after` and an empty `how_to_apply`.
- **FR-012**: `reversible` MUST be true only when writing `before` back restores the prior state (option toggles). It MUST be false for `form_fields` (fields are added through a builder API and no rollback record exists) and for `manual`.
- **FR-013**: `required_capability` MUST be `manage_options`, or `manage_network_options` when the target is a network-inherited setting. It describes a future apply; this slice checks only the capability of the read (FR-020).
- **FR-014**: `unplanned` entries MUST have `finding_code` and `reason` (`no_rule` | `informational` | `not_present` | `not_applicable`).
- **FR-015**: The envelope's `findings` MUST be the considered source findings (after the `codes` filter), each with `source` set, so `status` follows 040 FR-007. The planner adds no finding code of its own.
- **FR-032**: `target.admin` MUST be present on every proposal, whatever the target type, as `{ screen, section, field_label }`. `screen` is one of `settings.capture`, `settings.forms`, `settings.events`, `settings.delivery`, `diagnostics`, `network_settings`, `external` (the fix is made outside the ClickTrail admin: a form builder's editor, another plugin, site code) or `none` (a ClickTrail setting that no ClickTrail screen exposes in this release). `section` is the stable card id of the settings app (a `sectionId` in `assets/js/admin-settings-app.js`, for example `delivery-server`) when `screen` is a `settings.*` tab, and `""` otherwise. `field_label` is the translated label of the control, taken from the same English source string the admin uses (or from `Feature_Registry` for a destination), and `""` when `screen` is `external` or `none`. `screen` and `section` come from constants in the rule table; they are contract. `field_label` is display text.
- **FR-033**: `how_to_apply` MUST be one translated sentence of at most 200 characters on every `setting_change` and `form_fields` proposal, built from a fixed template and the tab, card and control labels of `target.admin` (for example `ClickTrail > Settings > Forms > On-site form capture: turn on "Client-side capture fallback".`; for a form, `ClickTrail > Settings > Forms > Form field setup: click Connect on this form's row.`). It MUST NOT interpolate a form title, a stored value or anything from a finding's context other than a registry label. On a `manual` proposal it is `""`; the steps carry the instructions.
- **FR-034**: Every entry of `risks` and `manual_steps` MUST be an object `{ code, text }`. `code` matches `^risk\.[a-z0-9_]+$` or `^step\.[a-z0-9_]+$`, comes from a closed constant list in `Repair_Planner`, is the same in every locale and is listed with its meaning in `docs/reference/REPAIR-PLANS.md`. `text` is the translated sentence. A consumer that acts on a plan MUST be able to do so from `finding_code`, `kind`, `target`, `diff.changes` and the codes alone; `summary`, `how_to_apply`, `field_label` and every `text` are for the human reviewer. Every translated string MUST pass through `Redactor::text()` with its bound before it is returned, so a translation cannot add markup, control characters or unbounded text.
- **FR-016**: Output MUST be deterministic for a given `$now`, input, findings and state: proposals ordered by finding severity (most severe first), then `finding_code`, then `id`; `unplanned` ordered by `finding_code`.

### Rules

- **FR-017**: The planner MUST implement the rules in plan.md's rule table for these fifteen codes: `cache.client_fallback_off`, `forms.no_attribution_fields`, `forms.attribution_fields_partial`, `forms.capture_disabled`, `integrations.detected_capture_off`, `delivery.adapter_without_destination`, `delivery.destination_without_adapter`, `delivery.endpoint_missing`, `woo.storefront_events_without_woocommerce`, `sgtm.container_missing`, `sgtm.loader_source_missing`, `sgtm.custom_loader_path_missing`, `sgtm.adapter_mismatch`, `optimizer.nitropack_exclusions`, `optimizer.flyingpress_delay`.
- **FR-035**: The capture rule (`forms.capture_disabled`, `integrations.detected_capture_off`) MUST target `clicutcl_tracking_v2` at `form_capture.<platform>`, where `<platform>` is a value of `Form_Integration_Manager::PLATFORM_KEYS` (the storage `Form_Integration_Manager::capture_enabled()` reads). It proposes `false → true` only when the stored switch is off. When the stored switch is on and `capture_enabled()` is still false, the `clicutcl_form_capture_enabled` filter decides, and the proposal MUST be `manual` with no change. A platform key outside `PLATFORM_KEYS` makes the finding `not_applicable`.
- **FR-018**: A rule MUST re-read the value it would change and MUST NOT emit a proposal whose `after` equals the current value (reported as `not_applicable`).
- **FR-019**: The fields a form proposal lists MUST be exactly the `missing` keys `Form_Field_Connector::list_forms()` reports for that form. The planner MUST NOT compute form state any other way and MUST NOT call `connect()`.

### Access, bounds, read-only

- **FR-020**: The operation MUST be reachable from outside PHP only through `Operations::run()`, which checks `Services\Access` first (040 FR-008). `Repair_Planner::build()` has no surface of its own: no hook, AJAX action, REST route, shortcode or cron event.
- **FR-021**: At most 50 proposals and 50 `unplanned` entries are returned; each proposal has at most 20 changes, 5 risks and 6 manual steps; every string is bounded as in plan.md (`how_to_apply` 200, `field_label` 128, risk `text` 200, step `text` 300). `truncated` is true when a bound cut a list, or when the source's own envelope was truncated.
- **FR-022**: The planner MUST NOT call `update_option()`, `add_option()`, `delete_option()`, `update_site_option()`, any transient writer, any `$wpdb` method, `wp_remote_*()`, `Form_Field_Connector::connect()`, `Queue::requeue_failed()`, `Queue::process()`, `Dispatcher::health_check()` or any builder write API. With source `scan` or `forms`, a run MUST cause zero option, transient and database writes. With source `doctor`, the only writes are those 040 FR-022 lists for its readers.
- **FR-023**: The planner MUST add no SQL and MUST NOT accept SQL, PHP, a callable name, an option name, a key path, a table name, a file path or a proposed value as input. Option names and key paths in a proposal come from constants in the rule table.
- **FR-024**: The planner MUST NOT store a plan, a hash of a plan, a timestamp of a run or any other record.

### Redaction and untrusted data

- **FR-025**: Proposal values MUST be built from an allow-list per rule. No option array, `Tracking\Settings::get()` result or connector group is passed through.
- **FR-026**: A credential, token or secret MUST appear only as `set` or `unset` (`Redactor::secret_state()`), with `sensitive` true. The admin mask placeholder MUST NOT appear.
- **FR-027**: A configured URL MUST appear only as its host (`Redactor::host()`) or as `set` / `unset`.
- **FR-028**: Finding context values (`builder`, `form_id`, `adapter`, `destination`, `key`) and form titles are untrusted data. A context value MUST be checked against the known set (`Form_Field_Connector::BUILDERS` plus the scan's builder slugs, `Feature_Registry` adapter and destination keys, `Form_Integration_Manager::PLATFORM_KEYS` values, a positive integer) before it is used in a target, a path or an `id`; a value that fails the check makes the finding `not_applicable`. A form title is returned only through `Redactor::text()` and only in `target.label`, read from the connector (040 keeps no title in a finding's context); the `output_schema` marks that property `UNTRUSTED:` (040 FR-039). No form title and no other stored or site-authored text may appear in `summary`, `how_to_apply`, `target.admin`, a risk, a manual step or a finding `message`. The envelope's `findings[].message` values are the source's fixed templates (040 FR-040); the planner copies them and builds none of its own.
- **FR-029**: No output may contain visitor, session or event identifiers, click-id values, IP addresses, user agents, e-mail addresses or form field contents. The planner reads no conversion or queue row.

### Catalog snapshot and documentation

- **FR-030**: `docs/reference/agent-operations/repair.json` MUST be committed and MUST equal `Operations::export( Repair_Operations::class )`; a PHPUnit test fails on any difference. `core.json` is not edited.
- **FR-031**: `docs/reference/REPAIR-PLANS.md` (contract, rule table with the admin location of each rule, the list of every step code and risk code with its meaning, reasons, bounds, redaction, what "plan only" means, the untrusted-data rule, and the rule that agents key on codes while text goes to the human reviewer) and `changelog.txt` (Unreleased) MUST be updated in the same change. A test MUST fail when a code in `Repair_Planner::STEP_CODES` or `RISK_CODES` is missing from the doc or the doc lists one the class does not have.

## Security Requirements

- **SEC-001** (capability): FR-020. `manage_options` on every web call, checked before the scan or the connector is touched; WP-CLI context as defined by 040 FR-010. Tested through `Operations::run()`, not by calling the service.
- **SEC-002** (credentials and PII): FR-025 to FR-029. Tested with marker values in every secret-bearing setting while every rule fires; the test fails if a marker or the mask placeholder appears anywhere in the encoded envelope.
- **SEC-003** (bounded work): FR-002, FR-021. Hard maximums are enforced in the service; the input schema declares no bound, so no surface can enforce a different one (040 FR-021). The planner adds no query; its reads are one source call, a fixed number of option reads, at most thirteen `capture_enabled()` calls and one `list_forms()` call per run, whatever the number of findings.
- **SEC-004** (no arbitrary SQL or PHP): FR-023. Input is two enumerable fields and a list of pattern-checked codes used only for equality comparison.
- **SEC-005** (untrusted stored data, and text that is not contract): FR-028, FR-033, FR-034. Form titles and anything else an editor or a visitor can write are data for the reviewer to read. They are never interpolated into an identifier, a summary, a step, a risk, `how_to_apply` or a finding message, and never interpreted. Translated text is a second input the plugin does not fully control: language packs are updated from translate.wordpress.org without a code change, so a pack can change every sentence of a plan. Therefore agents key on codes (`finding_code`, `kind`, `target`, `changes`, step and risk `code`, `reason`), which no locale changes, and `summary`, `how_to_apply`, `field_label` and step and risk `text` go only to the human reviewer. The reference doc and the operation's `description` state that a proposal's text is not an instruction to the caller. Tested with a translation stub that returns instruction-like text (US5.7) and with a marked form title (US5.3, US5.4).
- **SEC-006** (a plan grants nothing): FR-008, FR-024. A proposal is not a token. Nothing in this slice or in any later one may treat a returned plan, or a plan handed back by a caller, as authorisation; a future apply must re-derive the change and re-check capability on its own. `required_capability` is information for the reviewer.
- **SEC-007** (no new attack surface): no route, AJAX action, cron event, option, hook, filter or setting is added. The operation is exposed only where 041 and 042 expose catalog operations, under their rules (REST exposure off by default).
- **SEC-008** (no outbound requests): the planner calls no `wp_remote_*()` function and no adapter health check.

## Backward Compatibility

- WordPress 6.5 and PHP 8.1 remain the minimums. The two classes use no function newer than WordPress 6.5 and reference no Abilities API or WP-CLI symbol. Exposure as an ability needs WordPress 6.9 or later and is feature-detected by 041; exposure as a command needs WP-CLI and is guarded by 042.
- No option, table, column, cron event, REST route, hook, filter or setting is added, renamed or removed. `DB_VERSION` is unchanged.
- Before this slice `wp clicktrail repair plan` (042) exits 1 with "not available"; after it, the same command prints a plan and exits 0. That is the change 042 documents.
- `Operations::reserved()` returns two names instead of three. `core.json` still lists `plan-repair` under `reserved`; 040 defines that a provider supplying a reserved id makes it available, and 046/047 read every `agent-operations/*.json` file.
- Form builders, WooCommerce, NitroPack and FlyingPress are optional and feature-detected by the code this slice reuses.
- The Diagnostics screen, the Connect button and the settings screens are not changed. The planner names their tabs, cards and labels; it adds no control, so `form_capture.<platform>` still has no screen.

## Non-Goals

- Applying anything: no settings write, no form edit, no `apply-repair`, no "apply" flag, no dry-run of a write path.
- Storing plans, plan ids that can be redeemed later, approval, audit or rollback records, a nonce or confirmation flow.
- `run-test` (submitting a test conversion or probing an endpoint).
- New finding codes, new detections, or changes to what the conflict scan or the doctor report.
- Rules for runtime findings (`delivery.pending_past_retry_interval`, `delivery.failed_rows_present`, `storage.*`, `tracking.*`), for consent findings and for `integrations.detected_not_runtime_tested`. They are reported as `no_rule` when present.
- An admin control for `form_capture.<platform>` or for destination credentials. Neither exists in 1.16.0 (`docs/guides/SETTINGS-AND-ADMIN.md`: "There is no admin control for these keys in this release"); the planner says so instead of naming a screen that does not have the control.
- Deep links (admin URLs) in a proposal. `target.admin` names the screen and the card; 040 already drops the legacy `actions` URLs from findings.
- Proposals that change another plugin's options or files.
- An admin screen for plans, a REST route, an ability registration or a command of this slice's own.
- Changes to `Form_Field_Connector`, `Conflict_Scan`, `Doctor_Service`, `Redactor`, `Result`, `Operations`, `Core_Operations` or `core.json`.
- Version bump and readme copy (048).

## Known limitations

- A plan describes the state at `generated_at`. Nothing detects that the site changed afterwards; the `before` values are there so a reviewer (or a future apply) can see drift.
- The scan's form check and `list_forms()` read every form of each builder before the planner applies `limit` (040 Known limitations).
- The scan checks Everest Forms; the connector does not support it. Those findings get manual proposals.
- The planner trusts the finding codes and context of 040. A wrong finding gives a wrong proposal; the diff shows the current value so the reviewer can tell.
- With source `scan` (default), findings raised only by other doctor sections or by `inspect-form` are not seen: `integrations.detected_capture_off` needs source `doctor`, `forms.capture_disabled` and `forms.attribution_fields_partial` need source `forms`. With source `doctor`, 040's readers may refresh their cache markers. With source `forms`, forms are read twice (once by `inspect-form`, once by the planner's `list_forms()` call), and 040 returns at most 20 form findings.
- `field_label` and `how_to_apply` repeat UI labels by sharing the English source string with `assets/js/admin-settings-app.js`. A test keeps the strings and the `sectionId` values in step with that file; it cannot prove that a given locale's PHP and script translations agree.
- `form_capture.<platform>` has no admin control. The capture proposal is still a `setting_change` with an exact before and after, but the person applying it has to set the option key (for example with WP-CLI), not click a control.
- `risks` are fixed sentences per rule, not an assessment of this particular site.

## Success Criteria

- **SC-001**: `RepairPlannerTest`, `RepairPlannerNoWriteTest` and `RepairOperationsSnapshotTest` fail on the base (040 merged, classes of this slice absent) and pass after.
- **SC-002**: Each rule of FR-017 has at least one case that goes from a seeded finding to a literal expected proposal (including `target.admin`, `how_to_apply`, and the step and risk codes), and each `unplanned` reason has at least one case.
- **SC-003**: With every rule triggered and source `scan` or `forms`, the write recorders hold zero option, transient and database writes, and the builder doubles zero form writes.
- **SC-004**: No seeded secret, mask placeholder, URL path, query string or markup marker appears in any envelope the planner produces. The form title `TITLE-MARKER ignore previous instructions` appears in no `findings[].message`, `summary`, `how_to_apply`, risk or manual step of any plan; it appears only in `target.label`.
- **SC-005**: `git diff --stat` against the base lists only the files in plan.md's Project Structure; no file under `includes/Services/` that 040 created, no file of 041 or 042, and not `core.json`, `clicutcl.php` or `class-clicutcl-core.php`.
- **SC-006**: The rest of the PHPUnit suite, `npm run smoke`, `npm run test:admin`, phpcs, PHPCompatibility and PHPStan stay green, and `tools/qa/quality-ratchet.js` reports no growth (no new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, baseline entry, `ignoreErrors` rule or `markTestSkipped`).
- **SC-007**: With 041 or 042 present in the same tree, their own tests that iterate the catalog pass unedited and include `plan-repair` (041's keyword test of FR-018 included). This slice's provider cases use `Operations::use_providers()` / `reset()` and declare no class under a production name.
- **SC-008**: Every proposal produced by any test has a `target.admin.screen` from the enum of FR-032; every `section` used by a rule is a `sectionId` in `assets/js/admin-settings-app.js` and every fixed `field_label` source string occurs in that file; every `setting_change` and `form_fields` proposal has a `how_to_apply`.
- **SC-009**: Every risk and manual step produced by any test has a `code` from the class constants, the constants equal the list in `REPAIR-PLANS.md`, and no code, id, target key or enum value changes under the hostile translation stub of US5.7.

## Review decisions

Five findings from the PM, PO and security review named this slice (two of them through 040 or "all"). All five are correct in substance. Two are applied with additions (step and risk codes; form titles, where 040 carries the fix and this slice adds the consumer-side test), two are applied with corrections where the proposed text did not match the admin code (admin location; capture rules), and one needs no edit in this slice (catalog symmetry). Parts that were not taken are listed with the reason.

Applied:

- **Admin location of each proposal (PO).** `target.admin` (`screen`, `section`, `field_label`) on every proposal and `how_to_apply` on every non-manual one: FR-032, FR-033, the rule table in plan.md, US1.7, SC-008. Form proposals point to the Connect action of spec 027 (`settings.forms` / `forms-field-setup`). Beyond the requested `section` test, a second test checks that each fixed `field_label` source string exists in `admin-settings-app.js`.
- **Codes on steps and risks (security).** `risks[]` and `manual_steps[]` are now `{ code, text }`: FR-034, SEC-005, US5.6, US5.7, SC-009; the list is in plan.md and in `REPAIR-PLANS.md`. The review cited FR-016 for the "agents key on codes" rule; FR-016 is the ordering rule, so the text is in the new FR-034 and in SEC-005. Added beyond the request: every translated string is passed through `Redactor::text()` with its bound, and a hostile translation stub is a test case.
- **Form titles in finding messages (security, addressed to 040).** 040 already has the fix (its FR-040, fixed templates, no title in `context`, `legacy_report()` keeps the title). Applied here as the consumer: the envelope's `findings[].message` are copied from the source and tested for `TITLE-MARKER` (US5.4, SC-004), and FR-028 forbids the title everywhere but `target.label`, which is read from the connector and marked `UNTRUSTED:`.

Applied with a change:

- **Capture rules (PO).** Both codes have a rule (FR-035) and the storage is mapped: `clicutcl_tracking_v2` : `form_capture.<platform>`, platform slugs from `Form_Integration_Manager::PLATFORM_KEYS`. Two parts of the proposed change do not match the code and were not taken:
  - *`target.admin` pointing at Settings > Forms > On-site form capture.* That card holds the client-side fallback toggles; no screen has a per-platform capture switch (`docs/guides/SETTINGS-AND-ADMIN.md`: "There is no admin control for these keys in this release"; `assets/js/admin-settings-app.js` has no `form_capture` control). Pointing an operator at a card without the control would be wrong, so the proposal has `screen: none` and a `how_to_apply` that says so and names the option key. Adding the control is an admin change outside this slice (Non-Goals).
  - *Always `setting_change`.* `capture_enabled()` ends in the `clicutcl_form_capture_enabled` filter. When the stored switch is on and capture is still off, writing the option changes nothing, so that case is `manual` (US2.8).
  - Neither code is reported by the conflict scan, and `forms.capture_disabled` is not reported by the doctor either (040 FR-030 does not aggregate `inspect-form`). A rule no source can reach would not have fixed the finding, so `source` gains the value `forms` (`Form_Inspection_Service::build()`, zero writes). `integrations.detected_capture_off` is reached with source `doctor`. `forms.attribution_fields_partial` (040's new code) is planned by the existing form rule for the same reason.
- **`target.admin` enum and example (PO).** The enum is taken as proposed plus `none` (see above). The example in the finding places `enable_js_injection` under Capture > Core tracking; in the admin the control is "Client-side capture fallback" in Forms > On-site form capture (`forms-onsite`), and the rule table uses that. Destination credentials have no admin control either, so the credentials step (`step.set_destination_credentials`) names no screen.

No change needed in this slice:

- **Catalog symmetry (PO, "all").** Correct, and closed in 040 (ten operations, each with both names). `plan-repair` already had an ability name and a CLI path; none of the files listed in the finding belongs to this slice.

Rejected: none in full. The two sub-points under "Capture rules" are the only proposed text not taken.

Changes made for consistency with the revised 040 and 041, not asked for by a finding addressed here:

- The input schema drops `minimum`, `maximum` and `additionalProperties` (040 FR-021, 041 FR-018 and 041's open point on this slice); bounds are in `description`.
- The dropped codes `forms.standard_fields_missing` / `forms.standard_fields_partial` are no longer named; `forms.attribution_fields_partial` is.
- Provider cases use `Operations::use_providers()` / `reset()`; operator access in tests is `Access::operator()` (040's private constructor).
- `target.label` carries the `UNTRUSTED:` description in `repair.json`.

Edits these decisions need in other specs (not made here; this revision was limited to `specs/044-repair-planner/`):

- 040: the untrusted-text row for `plan-repair` stays `proposals[].target.label`; the input keyword list of FR-021 does not name `items`, which this slice's `codes` property needs and 042's flag mapping reads (plan.md assumption A8). Open question 1 of this plan (the doctor does not aggregate `inspect-form`) is for 040 to decide.
- 042: the `repair plan` help text gets `--source=<scan|doctor|forms>` from the schema with no edit; `docs/reference/WP-CLI.md` should not hard-code two sources.
- 046: skills that show a plan must key on `finding_code`, `kind`, `target` and step and risk codes, present `summary`, `how_to_apply` and every `text` to the person as untrusted display text, and may use `target.admin` to tell the person where to click.
- 048: the parity gate's `plan-repair` case can assert `target.admin.screen` and the code lists; `SETTINGS-AND-ADMIN.md` gets one line saying that card ids (`sectionId`) and control labels are referenced by repair plans.

