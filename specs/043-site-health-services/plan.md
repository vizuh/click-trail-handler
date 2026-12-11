# Implementation Plan: Site Health tests and debug information backed by the services

**Branch**: `043-site-health-services` | **Date**: 2026-12-11 | **Spec**: [spec.md](spec.md)

**Input**: [spec.md](spec.md); `specs/040-application-services/plan.md` (service contracts); `includes/admin/class-sitehealth.php` on `main` @ `5a77d42`; WordPress core source on `6.5-branch` and trunk.

## Summary

`CLICUTCL\Admin\SiteHealth` becomes a renderer of service envelopes. It gains five direct tests, one `debug_information` callback, a shared result helper that adds `test` and `badge` to every result, and a cache test that reads the compatibility service. Two legacy states that the operator cannot act on (no cookie in the request, no recent admin heartbeat) become `good`. One production file changes. No class, hook of ours, option or query is added.

## Technical Context

**Language/Version**: PHP >= 8.1; WordPress >= 6.5

**Primary Dependencies**: `CLICUTCL\Services\*` from spec 040 (must be merged first). Nothing new.

**Storage**: none. No option, transient or table is read or written by this class beyond what it reads today; the services do their own reads.

**Testing**: PHPUnit 9.6 with `tests/bootstrap.php`; doubles this slice needs go in `tests/helpers/site-health-doubles.php`.

**Target Platform**: wp-admin (Tools > Site Health, Status and Info tabs) and the weekly Site Health cron check.

**Project Type**: single WordPress plugin.

**Performance Goals**: at most one `build()` per service per request. Status tab: five service builds (tracking health, form inspection, integrations, consent check, delivery health) plus compatibility for the cache test. Info tab: three builds. Cron: the same as the Status tab minus form inspection (`skip_cron`).

**Constraints**: quality ratchet (no new suppressions, baseline entries, skipped tests); no SQL; `tests/bootstrap.php` and every existing test file stay unedited; touched production files limited to `includes/admin/class-sitehealth.php`.

**Scale/Scope**: 1 production file (about 416 to about 800 lines), 2 new test files, 1 test helper, 4 docs.

## Constitution Check

`.specify/memory/constitution.md` is the unfilled template. The gates that apply are in `AGENTS.md`:

| Gate | How this plan meets it |
|---|---|
| Pin behaviour before code moves | Legacy outputs are pinned and green on the base before `test_cache_conflicts()` or the result helper changes (tasks T003 to T005). |
| Do not edit test expectations to fit | The four existing test files that touch `SiteHealth` are not edited. The cache superset (spec FR-020) and the two legacy status changes (spec FR-025) are stated requirement changes with their own new cases that fail on base; the pinned cases are written so that they pass on base and after, and are not altered. |
| Bug fixes include a test that fails on base | The `test`-key shape test fails on base for five tests (T007). |
| No loosened checks | No SQL, no WP-CLI function, no new suppression. |
| Docs triggers: admin surface, operations | `SETTINGS-AND-ADMIN.md`, `OPERATIONS-RUNBOOK.md`, `changelog.txt`. |
| Docs change in the same change as the code | The new attachment to core's `debug_information` filter is recorded in `HOOKS-REFERENCE.md` by this slice (T031), whether or not 041 has merged. It is not deferred to 048. |
| Docs triggers not hit | No ClickTrail hook, route, auth, storage or file-layout change: `REST-API.md`, `DATA-MODEL.md`, `CODE-MAP.md`, `PLUGIN-OVERVIEW.md` are not touched. |

## Decisions

| Decision | Reason |
|---|---|
| All logic stays in `SiteHealth`; no new production class | The slice's touched-file list is one file, and the mapping is rendering, which belongs to the admin class. If the file is judged too large in review, the follow-up is a `Site_Health_Renderer` class in its own slice. |
| `SiteHealth::__construct( ?callable $resolver = null )` | Services are static, so a test cannot seed their result otherwise. The resolver is `fn( string $service_class ): Result`; the default calls `$service_class::build()`. `Admin::init()` keeps calling `new SiteHealth()` and is not edited. |
| Tests call `Service::build()`, not `Operations::run()` | Direct tests run from cron with no user (spec 040, Decisions). The capability gate for the Info section is applied in the callback (FR-017). |
| Status rule is severity-based over a per-test code list | One rule, testable with a data provider; a code added to a service later cannot silently flip a Site Health status. `info` findings such as `consent.needs_verification` and `integrations.detected_not_runtime_tested` give `good` with a label that states the caveat, because a `recommended` that can never clear would only train people to ignore the screen. |
| Evidence sentence comes from a per-state table, not from `findings[].basis` | `tracking.no_attributed_conversion` has basis `runtime` (the absence was observed), yet what the site owner must be told is that capture rests on configuration only. The table makes each wording a reviewed decision. |
| The click-ID test is named `clicutcl_capture_evidence` | Stored conversions carry no click-ID signal (spec, Known limitations). The name must not promise more than the evidence. |
| Cookie-absent and heartbeat-missing become `good` with an "expected" label (spec FR-025) | Making the five hidden tests visible also makes these two visible as "should be improved" on almost every site: cron has no cookie, an administrator rarely arrives from a tagged link, and the heartbeat only says somebody opened a ClickTrail screen. Same reasoning as the `info` row above. Only `status` and `label` change; the descriptions already say the state may be normal. |
| `clicutcl_js_seen` stays registered | It reports the wp-admin diagnostics script, which `clicutcl_capture_evidence` does not cover, and removing a key from `add_tests()` is a larger compatibility change than a status. |
| No conversion at all is `good`, not `recommended` (spec FR-026) | A fresh install or a quiet site has no fault. The state row is matched before the severity rule, so the result does not depend on whether 040 still raises `tracking.no_attributed_conversion` there. It does depend on `data.conversions_seen` (A3). |
| Site-owner wording in descriptions | The description defines "campaign data" once and the basis sentences are short ("Seen on this site."). Internal limits (no stored click-ID signal) go to the runbook, not to the Site Health screen. |
| `test` and `badge` added to five legacy results | Verified in core source: `validateIssueData()` drops results without a string `test` on 6.5 and trunk. The existing `coverage_result()` becomes a call to the shared helper. |
| Cache list superset is accepted; host labels mapped back | "Identical where the old code detected the layer" is provable with pins. Filtering the detector's list down to the old four would keep Site Health and the conflict scan in disagreement, which is the defect being removed. See Open questions. |
| Info section gated by `Access`, tests not | The Info tab is a person reading detail that includes a host and an error message; the tests return only counts and constant labels. |
| No `actions` key on new results | A link is optional in core's template; leaving it out avoids building admin URLs in output that also runs in cron. The runbook says where to go for each test. |
| `clicutcl_form_mapping` sets `skip_cron` | `Form_Field_Connector::list_forms()` is unbounded (040 Known limitations); it should not run in a background check. |

## Class and file

`includes/admin/class-sitehealth.php`, `namespace CLICUTCL\Admin`, class `SiteHealth` (existing).

New imports: `CLICUTCL\Services\Access`, `Compatibility_Service`, `Consent_Check_Service`, `Delivery_Health_Service`, `Form_Inspection_Service`, `Integrations_Service`, `Redactor`, `Result`, `Status_Service`, `Tracking_Health_Service`.

| Member | Kind | Purpose |
|---|---|---|
| `MAX_DEBUG_FIELDS = 30` | public const | FR-012 |
| `MAX_NAMES = 5` | private const | names listed in one description |
| `LEGACY_CACHE_LABELS` | private const | `array( 'WP Engine' => 'WP Engine (host caching)', 'Cloudflare' => 'Cloudflare (possible caching/optimization)' )` |
| `__construct( ?callable $resolver = null )` | public | test seam |
| `register(): void` | public, changed | adds `add_filter( 'debug_information', array( $this, 'add_debug_information' ) )` |
| `add_tests( array $tests ): array` | public, changed | registers the five tests behind `class_exists()` |
| `test_capture_evidence(): array` | public, new | `Tracking_Health_Service` |
| `test_form_mapping(): array` | public, new | `Form_Inspection_Service` |
| `test_integration_evidence(): array` | public, new | `Integrations_Service` |
| `test_consent_verification(): array` | public, new | `Consent_Check_Service` |
| `test_delivery_backlog(): array` | public, new | `Delivery_Health_Service` |
| `add_debug_information( $info )` | public, new | Info section |
| `test_cache_conflicts(): array` | public, changed | list from `Compatibility_Service` |
| `test_cookie_seen(): array` | public, changed | cookie-absent branch: `status` `good` and the new label (FR-025); description expressions untouched |
| `test_js_seen(): array` | public, changed | not-seen branch: `status` `good` and the new label (FR-025); description untouched |
| `envelope( string $service_class ): ?array` | private, new | resolver call inside `try`/`catch ( \Throwable )`, `Result::to_array()`, memoised per instance; `null` on failure or missing class |
| `worst_status( array $findings, array $codes ): string` | private, new | FR-003 |
| `count_findings( array $findings, string $code ): int` | private, new | |
| `basis_sentence( string $basis ): string` | private, new | the two fixed sentences |
| `describe( array $sentences, string $basis ): string` | private, new | `<p>` + escaped sentences + basis sentence + `</p>` |
| `result( string $test, string $status, string $label, string $description ): array` | private, new | adds `test` and `badge`; replaces `coverage_result()` |
| `unavailable_result( string $test ): array` | private, new | FR-009 |
| `debug_field( string $label, $value, string $debug, bool $private = false ): array` | private, new | bounds value and debug |
| `yes_no( bool $value ): string` | private, new | translated Yes / No |

`ajax_ping()`, `maybe_schedule_status_update()`, `OPTION_STATUS` and the private `describe_*()` helpers are unchanged apart from FR-022 (`esc_html()` on three interpolated values in `describe_cookie_scope()`, only if the test proves it is needed).

## Hooks

| Hook | Kind | Core since | Callback | Priority | Verified |
|---|---|---|---|---|---|
| `site_status_tests` | filter | 5.2.0 (`skip_cron` key 5.6.0) | `add_tests` (existing) | 10 | core source, `class-wp-site-health.php` `get_tests()`; `WP_Site_Health::get_tests()` is in the 7.2 stubs |
| `debug_information` | filter | 5.2.0 | `add_debug_information` (new) | 10 | core source, `class-wp-debug-data.php` `debug_data()`; `WP_Debug_Data::debug_data()` and `format()` are in the 7.2 stubs |
| `admin_init`, `wp_ajax_clicutcl_sitehealth_ping` | actions | | unchanged | | |

No ClickTrail action or filter is added. The stubs carry signatures only, so the two filter names and their argument shapes were verified in the core source, not in the stubs.

Registration in `add_tests()`:

```php
$tests['direct']['clicutcl_capture_evidence'] = array(
	'label' => __( 'ClickTrail: Attribution capture evidence', 'click-trail-handler' ),
	'test'  => array( $this, 'test_capture_evidence' ),
);
// … clicutcl_integration_evidence, clicutcl_consent_verification, clicutcl_delivery_backlog likewise
$tests['direct']['clicutcl_form_mapping'] = array(
	'label'     => __( 'ClickTrail: Form attribution fields', 'click-trail-handler' ),
	'test'      => array( $this, 'test_form_mapping' ),
	'skip_cron' => true,
);
```

Each entry is added only when `class_exists()` is true for its service and for `CLICUTCL\Services\Result`.

## Data contracts

### Input

None. No callback reads `$_GET`, `$_POST`, an option or a constant to decide what to build. The filters pass core's arrays.

### Envelope consumed (from 040)

```text
schema        string
generated_at  string
status        string   ok | attention | critical        (not used for the Site Health status)
data          object   per service, fields below
findings[]    { code: string, severity: string, basis: string, message: string, context: object }
evidence[]    { id: string, basis: string, as_of: ?string, summary: string }
warnings[]    { code: string, message: string }
truncated     bool
```

`findings[].message` and `evidence[].summary` are not printed (they are translated service text of unknown length; this class has its own strings).

### Site Health result (output of every test callback)

```json
{
  "test": "clicutcl_delivery_backlog",
  "label": "Pending deliveries are past the retry interval",
  "status": "recommended",
  "badge": { "label": "ClickTrail", "color": "blue" },
  "description": "<p>4 deliveries are due and the oldest has waited 900 seconds. Seen on this site.</p>"
}
```

| Field | Type | Notes |
|---|---|---|
| `test` | string | registration key |
| `label` | string | plain text; core's template escapes it |
| `status` | string | `good | recommended | critical` |
| `badge.label` | string | `ClickTrail` (translated) |
| `badge.color` | string | `blue`, as `coverage_result()` uses today |
| `description` | string | HTML. Core prints it unescaped (`{{{ data.description }}}`), so this class escapes every dynamic value and writes only `<p>` |

Legacy results keep their own `description` strings; they gain `test` and `badge` only, apart from the two states under "Legacy status changes" below.

### Status rule

```text
considered = findings whose code is in the test's list
critical     if any considered severity == critical
recommended  if any considered severity in (high, medium)
good         otherwise
```

Envelope `null` (service threw or class missing) → `unavailable_result()`: `recommended`, label "ClickTrail check could not run", description "The check failed to run. Open ClickTrail > Diagnostics for details." with no basis sentence.

### Basis sentences

```text
runtime                     "Seen on this site."
configuration | inference   "Based on settings and installed plugins; not yet seen on this site."
```

Both are translatable strings. They are the last sentence of the description and appear once.

### Test: `clicutcl_capture_evidence` (Tracking_Health_Service)

Reads `data.storage_ready` (bool), `data.conversions_seen` (bool; any trusted conversion row exists; to be added by 040, see A3), `data.attributed_conversion_seen` (bool), `data.order_coverage.available` (bool), `data.order_coverage.windows[]` (`days` int, `eligible` int, `attributed` int). Considered codes: `tracking.no_attributed_conversion`. Not considered here (other tests own them): `tracking.order_coverage_low`, `tracking.heartbeat_missing`, `tracking.cookie_scope_fallback`.

| State (first match) | Status | Label | Basis |
|---|---|---|---|
| `storage_ready` false | recommended | Conversion storage is not ready, so capture cannot be observed | configuration |
| `attributed_conversion_seen` true | good | A stored conversion carries campaign data | runtime |
| a window with `attributed > 0` | good | Recent WooCommerce orders carry campaign data (with the count sentence below) | runtime |
| `conversions_seen` false | good (whatever the findings) | No conversions recorded yet | configuration |
| `conversions_seen` missing or not a bool (merged 040) | good (whatever the findings), plus "ClickTrail cannot tell yet whether any conversion is stored, so this is not reported as a problem." | No stored conversion carries campaign data yet | configuration |
| otherwise | by rule (`recommended` when the finding is present, else `good`) | No stored conversion carries campaign data yet | configuration |

The fourth row is a fresh install or a site without a conversion so far: nothing is wrong, so nothing is recommended. The last row is reached only when a conversion is stored and none carries campaign data. 040 is expected to raise `tracking.no_attributed_conversion` only in that case (`conversions_seen` true, `attributed_conversion_seen` false); the row order makes this test correct either way.

Description, fixed sentence: "Campaign data means a source with a medium or campaign (from UTMs or an ad click)." The description does not mention that no separate click-ID signal is stored; that is in the runbook. When coverage is available, one more sentence for the 7-day window: "%1$d of %2$d eligible WooCommerce orders in the last 7 days carry a first-touch source or a click ID." (integers through `number_format_i18n()`).

### Test: `clicutcl_form_mapping` (Form_Inspection_Service)

Reads `data.total_forms` (int), `data.builders[]` (`label` string, `capture_enabled` bool, `forms[].state` string), `truncated` (bool). Considered codes: `forms.no_attribution_fields` (medium), `integrations.detected_capture_off` (medium), `forms.attribution_fields_partial` (low), `forms.more_findings` (info).

| State (first match) | Status | Label |
|---|---|---|
| no builder in `data.builders` | good | No supported form builder is active |
| a builder with `capture_enabled` false, or `integrations.detected_capture_off` present | recommended | A form builder is active with ClickTrail capture off |
| an inspected form with state `none`, or `forms.no_attribution_fields` present | recommended | Some forms have no attribution fields |
| an inspected form with state `partial`, or `forms.attribution_fields_partial` present | good | Some forms have only part of the attribution fields |
| otherwise | good | Forms carry the attribution fields |

The data is read as well as the findings because the service keeps only its first 20 problems, in form order, so a medium problem after 20 low ones would be dropped (review fix). Basis: always configuration (a field in a form definition is not a captured submission). Description: counts of forms by `state` (`connected`, `partial`, `none`) computed from `data.builders[].forms[]`, the count in `forms.more_findings.context.count` when present, and "Only the first forms were inspected." when `truncated`. No title, no form id.

### Test: `clicutcl_integration_evidence` (Integrations_Service)

Reads `data.storage_ready` (bool), `data.items[]` (`label` string, `state` string), `data.runtime_keys_unmatched` (count only). Considered codes: `integrations.detected_capture_off` (medium), `integrations.detected_not_runtime_tested` (info).

| State (first match) | Status | Label | Basis |
|---|---|---|---|
| an item in `detected_capture_off` | recommended | An integration is detected with capture switched off | configuration |
| an item in `detected_not_runtime_tested` | good | Integrations detected, not runtime-tested | configuration |
| an item in `runtime_observed`, none of the above | good | Detected integrations have stored conversions | runtime |
| no item detected | good | No supported integration detected | configuration |

Description: up to 5 labels per state, each through `esc_html()`, "and %d more" beyond that; for the second state the sentence "Detected and switched on is not proof of capture: submit a test conversion and check ClickTrail > Conversions."; when `storage_ready` is false, "Conversion storage is not ready, so no integration can be confirmed."

### Test: `clicutcl_consent_verification` (Consent_Check_Service)

Reads `data.consent_mode.enabled` (bool), `data.consent_mode.mode` (string enum), `data.consent_mode.cmp_source` (string enum), `data.detected_cmps[]` (`label` string, max 10), `data.suggested_cmp_source` (string). Considered codes: `consent.disabled_with_cmp_detected` (medium), `consent.cmp_source_mismatch` (medium), `consent.enabled_without_cmp` (low), `consent.needs_verification` (info).

| State (first match) | Status | Label |
|---|---|---|
| `consent.cmp_source_mismatch` | recommended | The consent source does not match the detected consent plugin |
| `consent.disabled_with_cmp_detected` | recommended | A consent plugin is detected but Consent Mode is off |
| `consent.enabled_without_cmp` | good | Consent Mode is on and no consent plugin was detected |
| `consent.needs_verification` | good | Consent Mode is configured; its behaviour needs verification |
| otherwise | good | Consent Mode is off |

Basis: always configuration. Description names mode, source and up to 5 CMP labels (escaped) and, when enabled: "ClickTrail cannot observe a visitor's consent decision from wp-admin. Verify in a browser with consent denied and granted."

### Test: `clicutcl_delivery_backlog` (Delivery_Health_Service)

Reads `data.enabled` (bool), `data.queue.ready` (bool), `data.queue.pending`, `.failed`, `.due_now` (int), `data.queue.overdue_seconds` (?int), `data.queue.max_attempts_allowed` (int), `data.scheduler.cron_scheduled`, `.action_scheduler` (bool). Never reads `data.endpoint_host`, `data.adapter` or `data.last_error`. Considered codes: `storage.table_not_ready` with context `table: queue` (high when enabled, info otherwise, as built by 040), `delivery.pending_past_retry_interval` (high), `delivery.endpoint_missing` (high), `delivery.failed_rows_present` (medium), `delivery.scheduler_missing` (medium).

| State (first match) | Status | Label | Basis |
|---|---|---|---|
| `enabled` false | good | Server-side delivery is off | configuration |
| `storage.table_not_ready` | by rule | The delivery queue table is not ready | runtime |
| `delivery.pending_past_retry_interval` | recommended | Pending deliveries are past the retry interval | runtime |
| `delivery.endpoint_missing` | recommended | Server-side delivery is on without an endpoint | configuration |
| `delivery.scheduler_missing` | recommended | No scheduler is set to run the delivery queue | runtime |
| `delivery.failed_rows_present` | recommended | Some deliveries failed after all retries | runtime |
| otherwise | good | The delivery queue is within its retry interval | runtime |

When `enabled` is false, the status is `good` whatever the findings (040 downgrades them to `info`). Description: `pending`, `due_now`, `failed` and `overdue_seconds` as integers; "The queue runs every 5 minutes; rows wait this long when WP-Cron is not running." for the backlog state.

### Legacy status changes (spec FR-025)

| Test | State | Base | After | Label after | Description |
|---|---|---|---|---|---|
| `test_cookie_seen()` | cookie absent, Consent Mode on or off | `recommended`, "Attribution cookie not present in request" | `good` | Attribution cookie not in this admin request (expected unless you arrived from a tagged link) | unchanged (both variants) |
| `test_js_seen()` | no option, or last ping 24 hours or more ago | `recommended`, "Admin diagnostics script not seen recently" | `good` | Admin diagnostics heartbeat not recorded in the last 24 hours (expected until a ClickTrail admin screen is opened) | unchanged |

The cookie-present and heartbeat-seen states are unchanged. Neither test can return `recommended` after this slice; both are informational and appear under passed tests. `ajax_ping()` and the option are untouched (FR-023).

### Debug information section

Added as `$info['clicktrail']`:

```json
{
  "label": "ClickTrail",
  "description": "State of the ClickTrail plugin. Fields marked private are not included when you copy the report.",
  "show_count": false,
  "private": false,
  "fields": {
    "plugin_version": { "label": "Version", "value": "2.0.0", "debug": "2.0.0", "private": false }
  }
}
```

Field shape: `label` string (translated); `value` string, int, or one-level `array<string,string>`; `debug` string, locale-independent; `private` bool. Core's Info table escapes `label` and `value` (`site-health-info.php`), and `WP_Debug_Data::format()` skips fields whose `private` is `true`.

Fields, in order (26; bound 30):

| Key | Source (envelope field) | Value type | Private |
|---|---|---|---|
| `plugin_version` | status `data.plugin_version` | string | no |
| `db_version` | status `data.db.version` / `data.db.expected_version` as `"6 (expected 6)"` | string | no |
| `tables` | status `data.db.tables.*` as `{ events: ready|not ready|not checked, … }` (4 keys) | array | no |
| `feature_flags` | status `data.feature_flags` keys that are true, max 10, then count | string | no |
| `module_client_fallback` | status `data.modules.client_fallback` | bool text | no |
| `module_consent_mode` | status `data.modules.consent_mode` | bool text | no |
| `module_cross_domain` | status `data.modules.cross_domain` | bool text | no |
| `module_whatsapp` | status `data.modules.whatsapp` | bool text | no |
| `module_gtm_mode` | status `data.modules.gtm_mode` (enum) | string | no |
| `surfaces_failed` | status `data.surfaces.failed` count | int | no |
| `abilities_api` | compatibility `data.abilities_api.available` | bool text | no |
| `caching` | compatibility `data.caching`, max 10 | string | no |
| `flyingpress` | compatibility `data.optimizer.flyingpress` | bool text | no |
| `call_tracking` | compatibility `data.call_tracking`, max 10 | string | no |
| `woocommerce` | compatibility `data.woocommerce.active` + `.hpos` as `active, HPOS on|off|unknown` or `inactive` | string | no |
| `action_scheduler` | compatibility `data.action_scheduler` | bool text | no |
| `object_cache` | compatibility `data.object_cache` | bool text | no |
| `delivery_enabled` | delivery `data.enabled` | bool text | no |
| `delivery_adapter` | delivery `data.adapter` through `Redactor::key()` | string | no |
| `delivery_endpoint_host` | delivery `data.endpoint_host` | string | **yes** |
| `delivery_queue` | delivery `data.queue` as `{ ready, pending, due_now, failed }` | array | no |
| `delivery_overdue_seconds` | delivery `data.queue.overdue_seconds` | int or "none" | no |
| `delivery_scheduler` | delivery `data.scheduler` as `cron` / `action scheduler` / `none` | string | no |
| `delivery_last_error_code` | delivery `data.last_error.code` through `Redactor::key()` | string | no |
| `delivery_last_error_at` | delivery `data.last_error.at` | string (UTC ISO) | no |
| `delivery_last_error` | delivery `data.last_error.message` through `Redactor::error_text( …, 200 )` | string | **yes** |

Rules:

- Every string value and `debug` passes `Redactor::text( $value, 200 )`. Service output is already redacted (040 FR-012 to FR-016); this second bound protects the section if a service field later grows.
- Core's `format()` prints `undefined` for an empty value, so empty strings are replaced by a translated "none" (`debug`: `none`) and booleans by "Yes"/"No" (`debug`: `true`/`false`).
- Not included, on purpose: WordPress and PHP versions, multisite, environment type (core's own sections have them); `site.*`; `wp_cli.runtime`; any `findings[]` or `evidence[]` text; `recent.*` counts.
- A `null` envelope for a service gives one field `<service>_unavailable` (value "unavailable", `debug` `unavailable`) in place of that service's fields.
- The builder appends through one private method that refuses a 31st field.

### Cache test

```text
labels = compatibility data.caching (string[], max 20), each mapped through LEGACY_CACHE_LABELS (identity when absent)
empty  -> existing "good" array (same three strings as today) + test + badge
else   -> existing "recommended" array, same sprintf, esc_html( implode( ', ', labels ) ) + test + badge
```

Compatibility envelope `null` (service missing or threw): `Setup_Detector::detect_caching()` is called directly with the same mapping, so the test never loses its answer. Detector order (`WP Rocket`, `LiteSpeed Cache`, `WP Super Cache`, `Autoptimize`, `NitroPack`, `SiteGround Optimizer`, `W3 Total Cache`, `WP Engine`, `Cloudflare`) keeps the legacy relative order, so legacy-only combinations produce the same string.

## Reuse

| Existing code | Used for | Changed |
|---|---|---|
| `Admin\SiteHealth` | host of everything | yes |
| `Services\Tracking_Health_Service::build()` | capture evidence | no |
| `Services\Form_Inspection_Service::build()` | form mapping | no |
| `Services\Integrations_Service::build()` | integration evidence | no |
| `Services\Consent_Check_Service::build()` | consent verification | no |
| `Services\Delivery_Health_Service::build()` | delivery backlog, Info section | no |
| `Services\Compatibility_Service::build()` | cache test, Info section | no |
| `Services\Status_Service::build()` | Info section | no |
| `Services\Result::to_array()` | the only way envelopes are read | no |
| `Services\Access::from_runtime()->check()` | Info section gate | no |
| `Services\Redactor::text()`, `key()`, `error_text()` | second bound on debug values | no |
| `Intelligence\Order_Attribution_Coverage` | unchanged in the coverage test; its counts reach the capture test only through tracking health | no |
| `Admin\Setup_Detector::detect_caching()` | fallback for the cache test | no |
| `coverage_result()` | replaced by `result()`; the coverage test's output is unchanged | removed after a repository-wide string search |

## WordPress API verification

In the 7.2 stubs (`php-stubs/wordpress-stubs`): `add_filter`, `add_action`, `__`, `_n`, `esc_html`, `esc_html__`, `number_format_i18n`, `current_user_can` (through `Access`), classes `WP_Site_Health` (`get_tests()`) and `WP_Debug_Data` (`debug_data()`, `format()`). All predate WordPress 6.5.

In the core source read on 2026-12-11 (`6.5-branch` and trunk unless noted):

- `validateIssueData()` in `wp-admin/js/site-health.js` requires string `test`, `label`, `description`; `appendIssue()` returns early otherwise; direct results reach it through `SiteHealth.site_status.direct` (both branches).
- `wp-admin/site-health.php` template prints `{{ data.label }}` escaped, `{{{ data.description }}}` and `{{{ data.actions }}}` unescaped, and the badge only inside `<# if ( data.badge ) #>` (trunk).
- `WP_Site_Health::wp_cron_scheduled_check()` runs callable direct tests and honours `skip_cron` (both branches); `perform_test()` applies `site_status_test_result` (trunk).
- `debug_information` filter and its documented section and field keys (`label`, `description`, `show_count`, `private`, `fields[].label|value|debug|private`) in `class-wp-debug-data.php`; `format()` skips private sections and fields and uses `debug` for the copied text (trunk).
- `wp-admin/site-health-info.php` escapes field labels and values with `esc_html()` (trunk).

Assumptions (not verified):

- **A1**: the trunk-only readings above (template, `format()`, Info table escaping) are the same on 6.5 to 7.2. They concern code that has been stable since 5.2, but only `site-health.js` and `skip_cron` were checked on `6.5-branch`.
- **A2**: on multisite, `view_site_health_checks` is limited to super admins. From memory of core's capability map, not read.
- **A3**: the 040 services exist with the names, data fields, finding codes and severities of `specs/040-application-services/plan.md`, plus `data.conversions_seen` on `get-tracking-health`, which the review asked 040 to add and which that plan did not list on 2026-12-11. T001 re-reads them as merged and stops if the field is missing.
- **A4**: PHPStan accepts the nested array reads on `Result::to_array()` output at the project's level without new errors. If it needs shapes, they are added as `@phpstan-type` or local `is_array()` / `isset()` guards, never as an ignore.
- **A5**: no browser run. That the five legacy tests appear on the screen after the fix is inferred from the core source and the PHP shape test.

## Project Structure

```text
specs/043-site-health-services/
├── spec.md
├── plan.md
└── tasks.md

includes/admin/class-sitehealth.php                  (touched)

tests/helpers/site-health-doubles.php                (new: guarded add_filter / esc_html / number_format_i18n doubles if the bootstrap lacks them, envelope seed helpers)
tests/unit/SiteHealthServiceTestsTest.php            (new)
tests/unit/SiteHealthDebugInformationTest.php        (new)

docs/guides/OPERATIONS-RUNBOOK.md                    (touched: Site Health section)
docs/guides/SETTINGS-AND-ADMIN.md                    (touched: "Site Health tests" list)
docs/reference/HOOKS-REFERENCE.md                    (touched: `debug_information` line in the core-hooks section; section created if absent)
changelog.txt                                        (touched: Unreleased)
```

**Structure Decision**: no new directory and no new production file. `docs/guides/SETTINGS-AND-ADMIN.md`, `docs/reference/HOOKS-REFERENCE.md` and `tests/helpers/site-health-doubles.php` are additions to the file list the release plan gave for this slice; the first is required by the AGENTS.md admin trigger (that file enumerates the Site Health tests), the second records the new attachment to a core hook in the same change, the third keeps `tests/bootstrap.php` unedited.

Expected overlaps with other wave 2 slices: `docs/guides/OPERATIONS-RUNBOOK.md` (045, different section), `docs/guides/SETTINGS-AND-ADMIN.md` (041, feature-flag list, different section), `docs/reference/HOOKS-REFERENCE.md` (041 adds the section for the two Abilities API actions; this slice adds one line next to them, or creates the section when 041 is not merged), `changelog.txt` (every slice appends under Unreleased).

## Test design

- **Seeding**: a test builds `Services\Result` objects with the public API of 040 (`new Result( $schema, $now )`, `set_data()`, `add_finding()`, `add_evidence()`) and passes `new SiteHealth( $resolver )` where `$resolver` returns the seeded result for a service class and throws for a class the case does not expect (so a test also proves which service a callback reads).
- **Legacy pins** (pass on base): for each legacy test and each of its states, `status`, `label`, `description` compared with literals taken from the base commit's output. Comparison reads those three keys only, so the added `test` and `badge` do not disturb it. For the two states FR-025 changes (cookie absent, heartbeat missing) the pin compares `description` only, so the pin group still passes unedited on base and after. Cache pins use `@runInSeparateProcess` where a constant must be defined (constants cannot be undefined), and `$_SERVER['HTTP_CF_RAY']` cannot be seeded through `filter_input()`, so the Cloudflare and WP Engine cases seed the compatibility envelope after the change and are pinned on base only for the constants that `defined()` can express; the host-label mapping is asserted on the seeded envelope.
- **Legacy status changes** (fail on base): cookie absent (Consent Mode on, off) and heartbeat missing (no option, ping 2 days old) return `good` with the new labels; one case runs every callback of `add_tests()` that is not `skip_cron` with an empty `$_COOKIE` and no heartbeat option, as the cron check does, and asserts that neither `clicutcl_cookie_seen` nor `clicutcl_js_seen` is `recommended`.
- **Shape**: one data provider over every key of `add_tests( array() )['direct']`, calling the callback and applying the PHP port of `validateIssueData()` plus the badge and status checks.
- **Status mapping**: one data provider per service-backed test, one row per state of its table (seeded envelope → expected status, label and basis sentence).
- **Content**: seeded form titles, attribution values, an endpoint host and a last-error message must not appear in any description; a seeded integration label containing `<b>` must appear escaped.
- **Debug section**: `ServicesRedactionTest`'s seed helpers (040, `tests/helpers/services-doubles.php`) with the real services for the redaction cases; seeded envelopes for shape, bound (a status envelope with 40 feature flags and long strings still gives at most 30 fields and values of at most 200 characters), privacy flags and the unavailable case. The "copied report" check reproduces core's rule in the test: concatenate `debug` (else `value`) of fields whose `private` is not `true`.
- **Registration**: `register()` records `debug_information` in the hook recorder; `add_tests()` has the five keys and `skip_cron` on the form test.

## Risks

| Risk | Mitigation |
|---|---|
| 040 lands with different field names or codes | T001 compares the merged code with this plan and updates the tables (names only); the per-test code lists are constants in one place. |
| Five legacy tests become visible and some sites see new "recommended" items | The two that were `recommended` on almost every site for a reason the operator cannot change become `good` (FR-025). The remaining ones (cache layer detected, FlyingPress active) are actionable and were already counted. Stated in Backward Compatibility, the `Changed:` changelog entry and the runbook; the readme and upgrade-notice wording is handed to 048. |
| 040 merges without `data.conversions_seen` | T001 stops and raises it against 040. Without the field the "No conversions recorded yet" state cannot be told apart and a fresh install would show `recommended`. |
| Form inspection slows the Status tab on sites with thousands of forms | `skip_cron`; recorded as a known limitation; a bounded read belongs to the connector's own slice. |
| A service field is later widened and flows into the Info section | Allow-list by field name, second bound through `Redactor::text()`, and the redaction test runs the real services with markers. |
| Unescaped legacy descriptions become rendered HTML | FR-022 and its test. |
| `class-sitehealth.php` nearly doubles in size | Private helpers keep each test callback short; extraction to a renderer class is noted as follow-up, not done here. |

## Open questions

1. **Cache superset.** This plan lets Site Health list NitroPack, SiteGround Optimizer and W3 Total Cache, which the base commit's copy did not. If "output stays identical" is meant strictly, the alternative is to filter the service's list to the six legacy labels; Site Health and the conflict scan would then still disagree on those three.
2. **Click-ID evidence.** The first test cannot say "a click ID was captured" (no stored signal; 040 open question 4). It is delivered as capture evidence; the limit is stated in the runbook, not in the test description. A click-ID-specific test needs a stored column or a query on order meta in its own slice.
3. **Status of `info` findings.** `integrations.detected_not_runtime_tested` and `consent.needs_verification` give `good` with a caveat label. If the release wants them counted as "recommended", it is a one-row change per table, at the cost of an item that cannot clear on sites that never convert through that integration. The review went the other way (cookie, heartbeat and no-conversion states are now `good` too), so the default stands.
4. **`SECURITY-PRIVACY.md`.** The Info section is a new place where plugin state can leave the site in a pasted report. This slice documents it in the runbook; whether the security guide should also say it is left to 048, which owns the agent-access section there.
5. **`HOOKS-REFERENCE.md`.** Closed: this slice adds the `debug_information` line itself (T031) and creates the core-hooks section if 041 has not merged. 048 FR-034, its plan.md line 354 and its T047 still carry the conditional clause and should drop it.
6. **`data.conversions_seen` in 040.** The "No conversions recorded yet" state needs it; `specs/040-application-services/plan.md` must add the field and narrow `tracking.no_attributed_conversion` to "conversions exist, none attributed".
7. **Release copy in 048.** 048 FR-031 should require a Site Health line in the `readme.txt` `= 2.0.0 =` changelog and "Site Health shows additional ClickTrail checks" in the upgrade notice. This slice supplies the wording in its PR description (T031).
