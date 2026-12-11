# Feature Specification: Site Health tests and debug information backed by the services

**Feature Branch**: `043-site-health-services` (wave 2; branches from the merged 040 work)

**Created**: 2026-12-11

**Status**: Implemented on branch `claude/agentic-043-site-health-services` (on the merged 040 base), 2026-12-11. Run: PHPUnit (stubbed WordPress), phpcs, PHPStan and the quality ratchet, all green; nothing run on a live WordPress site. Where the merged 040 code differs from the names below, the code was followed; see "Implementation notes" in [tasks.md](tasks.md) (in particular: `data.conversions_seen` is not in the merged tracking-health envelope, and the queue-table finding is `storage.table_not_ready` at `high`, not `delivery.queue_table_not_ready` at `critical`). Original status: Draft. Nothing is implemented or run. `includes/Services/` (spec 040) does not exist on `main` @ `5a77d42` (plugin 1.16.0), so every 040 class, method, finding code and data field named here is the contract of `specs/040-application-services/plan.md` as it stood on 2026-12-11, not code that was read. Statements about `includes/admin/class-sitehealth.php` and `Setup_Detector` were read from `main` @ `5a77d42`. Statements about WordPress core Site Health behaviour were read from the core source (`wp-admin/js/site-health.js`, `wp-admin/site-health.php`, `wp-admin/site-health-info.php`, `wp-admin/includes/class-wp-site-health.php`, `wp-admin/includes/class-wp-debug-data.php`) on the `6.5-branch` and on trunk on 2026-12-11; no WordPress site was run. Revised on 2026-12-11 after the PM, PO and security review; what was applied, adapted or left to another slice is in [Review decisions](#review-decisions).

**Input**: Release plan for agent readiness, slice 043: "Site Health tests and debug information backed by the services". Depends on 040-application-services. Related slices: 041 (abilities), 042 (WP-CLI), 044 (repair planner), 048 (release integration).

## Context

`CLICUTCL\Admin\SiteHealth` (`includes/admin/class-sitehealth.php`, instantiated in `Admin::init()` at `includes/admin/class-admin.php:84-85`) registers six direct tests on `site_status_tests` and an AJAX heartbeat. Three facts about it shape this slice:

1. **Five of the six tests are not shown on the Site Health screen.** WordPress passes every direct result to `appendIssue()` in `site-health.js`, and `validateIssueData()` drops a result unless `test`, `label` and `description` are all strings (present on `6.5-branch` and on trunk). Only `test_order_attribution_coverage()` adds `test` (through `coverage_result()`, whose docblock states the rule). `test_cache_conflicts()`, `test_flyingpress_delay()`, `test_js_seen()`, `test_cookie_seen()` and `test_conversion_semantics()` return `status`, `label` and `description` only. Their statuses are still counted by the weekly cron check (`WP_Site_Health::wp_cron_scheduled_check()`), which feeds the dashboard "Site Health Status" widget, so they move the count without being listed.
2. **The tests compute their own answers.** `test_cache_conflicts()` holds a private copy of cache detection that has drifted from `Setup_Detector::detect_caching()`: it knows four plugins and two host hints, the detector knows seven plugins and the same two hosts, with different host labels (`WP Engine (host caching)` and `Cloudflare (possible caching/optimization)` against `WP Engine` and `Cloudflare`). Site Health and the Diagnostics conflict scan can therefore disagree about the same site.
3. **There is no `debug_information` section.** Nothing from ClickTrail appears under Tools > Site Health > Info, so a support request cannot include the plugin's state through the "Copy site info to clipboard" button.

Spec 040 provides read-only services that return one envelope with findings (stable `code`, `severity`, `basis`) and evidence. This slice makes Site Health a consumer of them: five new tests render service findings, an Info section renders three service results, and the cache test takes its list from the compatibility service.

## Definitions

- **Envelope, finding, evidence basis**: as in spec 040 (`runtime | configuration | inference`).
- **Service-backed test**: a Site Health direct test whose status and wording are derived only from one service envelope.
- **Legacy tests**: the six tests that exist on `main` @ `5a77d42`.
- **Copied report**: the text produced by `WP_Debug_Data::format( $info, 'debug' )` for the "Copy site info to clipboard" button. It leaves out a field whose `private` is `true` and a section whose `private` is true.

## User Scenarios & Testing

### User Story 1 - Site Health says what was observed and what is only configured (Priority: P1)

A site owner opens Tools > Site Health and sees, for each ClickTrail area, whether the statement rests on something the plugin observed on this site (a stored conversion, a queue row) or only on settings and detected plugins.

**Why this priority**: it is the reason for the slice. An active form plugin with capture switched on is not proof that a submission was captured, and today no screen says so.

**Independent Test**: `tests/unit/SiteHealthServiceTestsTest.php` injects a seeded `Services\Result` per service and asserts the returned Site Health array.

**Acceptance Scenarios**:

1. **Given** tracking health reports `attributed_conversion_seen: true`, **Then** `clicutcl_capture_evidence` is `good` and its description contains the runtime-evidence sentence.
2. **Given** tracking health reports `conversions_seen: true` and `attributed_conversion_seen: false` with finding `tracking.no_attributed_conversion`, **Then** the test is `recommended` and its description contains the configuration-only sentence and not the runtime one.
3. **Given** tracking health reports `storage_ready: false`, **Then** the test is `recommended` with the "storage not ready" label and makes no statement about capture.
4. **Given** form inspection reports a form with finding `forms.standard_fields_missing`, **Then** `clicutcl_form_mapping` is `recommended`, names the number of affected forms and contains no form title.
5. **Given** the integrations service reports one item in state `detected_not_runtime_tested` and none in `detected_capture_off`, **Then** `clicutcl_integration_evidence` is `good`, its label says detected and not runtime-tested, and its description lists the integration label and the configuration sentence.
6. **Given** an item in state `detected_capture_off`, **Then** the test is `recommended`.
7. **Given** consent check reports only `consent.needs_verification`, **Then** `clicutcl_consent_verification` is `good` with the "needs verification" label and the configuration sentence; **Given** `consent.cmp_source_mismatch` or `consent.disabled_with_cmp_detected`, **Then** it is `recommended`.
8. **Given** delivery health reports `delivery.pending_past_retry_interval` with delivery enabled, **Then** `clicutcl_delivery_backlog` is `recommended`, shows `due_now` and the overdue time as numbers, shows no endpoint, and contains the runtime sentence; **Given** `delivery.queue_table_not_ready` at severity `critical`, **Then** it is `critical`; **Given** `enabled: false`, **Then** it is `good` with the "delivery is off" label.
9. **Given** any service-backed test in any seeded state, **Then** the result has a string `test` equal to its registration key, a string `label`, `status` in `good | recommended | critical`, `badge` with string `label` and `color`, and a string `description` in which every value that came from an envelope is HTML-escaped.
10. **Given** a service that throws, **Then** the test returns `recommended` with the "check could not run" label, no exception text, and the other tests still return their results.
11. **Given** tracking health reports `storage_ready: true`, `conversions_seen: false` and no order window with `attributed > 0` (a fresh install, or a site that has recorded no conversion yet), **Then** `clicutcl_capture_evidence` is `good` with the label "No conversions recorded yet" and the configuration sentence, whether or not the envelope carries `tracking.no_attributed_conversion`.

---

### User Story 2 - A support report carries ClickTrail's state without secrets (Priority: P1)

A site owner opens Tools > Site Health > Info, finds a "ClickTrail" section and copies the site info into a support request. The report says which version, schema, modules and delivery state the site has. It contains no credential, endpoint, identifier or attribution value.

**Why this priority**: copied reports are pasted into public forums. A leak here is not recoverable.

**Independent Test**: `tests/unit/SiteHealthDebugInformationTest.php` seeds the marker values of spec 040 User Story 2 and asserts on the section array and on the text built from its non-private fields.

**Acceptance Scenarios**:

1. **Given** an administrator, **When** the `debug_information` filter runs, **Then** `$info['clicktrail']` exists with a `label`, `show_count` false, `private` false and at most 30 fields, and no other key of `$info` is changed.
2. **Given** settings seeded with `SECRET-MARKER-1`, `SECRET-MARKER-2`, the endpoint `https://collect.example.test/path?key=SECRET-MARKER-3` and a last delivery error `HTTP 401 from https://collect.example.test/g/collect?api_secret=SECRET-MARKER-4 for jane@example.test`, **Then** no field value or `debug` value contains a marker, a URL path, a query string or the e-mail address.
3. **Given** the same seed, **Then** the endpoint appears only as the host `collect.example.test`, in a field whose `private` is `true`; the last error message is in a field whose `private` is `true`; the text built from the non-private fields contains neither.
4. **Given** conversion rows seeded with marker source, medium, campaign, `visitor_id`, `session_id` and `event_id` values, **Then** none appears in the section (the section reads no conversion row).
5. **Given** a web request from a user without `manage_options`, **Then** the filter returns `$info` unchanged.
6. **Given** every field, **Then** `label` is a string, `value` is a string, integer or a one-level array of strings, and `debug` (when present) is a string that does not depend on the site locale.
7. **Given** a service that throws, **Then** its fields are replaced by one field "unavailable" and the rest of the section is still built.

---

### User Story 3 - The cache test and the conflict scan agree (Priority: P2)

Site Health and Diagnostics name the same caching layers because both read `Setup_Detector::detect_caching()`, the first through the compatibility service.

**Independent Test**: cache cases in `tests/unit/SiteHealthServiceTestsTest.php`: the pin group passes before and after; the superset cases fail before.

**Acceptance Scenarios**:

1. **Given** no caching layer, **Then** `test_cache_conflicts()` returns the same `status`, `label` and `description` as on the base commit.
2. **Given** any combination of WP Rocket, LiteSpeed Cache, WP Super Cache, Autoptimize, the WP Engine hint and the Cloudflare hint, **Then** `status`, `label` and `description` are byte-identical to the base commit, including the host labels `WP Engine (host caching)` and `Cloudflare (possible caching/optimization)` and the order of the list.
3. **Given** NitroPack, SiteGround Optimizer or W3 Total Cache (which the base commit does not detect here), **Then** the test is `recommended` and lists it. This is the one intended output change of this story.
4. **Given** `class-sitehealth.php` after the change, **Then** it contains no `defined( 'WP_ROCKET_VERSION' )`, `LSCWP_V`, `WPCACHEHOME` or `AUTOPTIMIZE_PLUGIN_VERSION` check of its own.

---

### User Story 4 - Legacy tests are listed on the Site Health screen (Priority: P2)

The five legacy tests that WordPress discards today carry the keys the screen needs, so what the cron count includes is also what the screen lists. Two of them report a state the operator cannot change as "should be improved" (no attribution cookie in the admin's own request; no ClickTrail admin screen opened in the last 24 hours). Once listed, they would show as standing false alarms, so those two states become `good` with a label that says the state is expected.

**Independent Test**: shape cases in `tests/unit/SiteHealthServiceTestsTest.php`. They fail on the base commit for the five tests and pass for the coverage test, which is the evidence the fix is needed. The status-change cases (scenarios 4 to 6) also fail on the base commit.

**Acceptance Scenarios**:

1. **Given** each legacy test callback in each of its states, **Then** the result has a string `test` equal to its key in `add_tests()` and a `badge` with string `label` and `color`.
2. **Given** the pinned states of every legacy test, **Then** `status`, `label` and `description` are unchanged by this slice. The exceptions are the cache superset cases of User Story 3 and the `status` and `label` of the two states of scenarios 4 and 5.
3. **Given** an attribution option whose `cookie_scope` value contains markup, **Then** the description of `test_cookie_seen()` contains no unescaped `<`.
4. **Given** a request without the attribution cookie (Consent Mode on or off), **Then** `test_cookie_seen()` returns `good` with the label "Attribution cookie not in this admin request (expected unless you arrived from a tagged link)" and the same `description` as on the base commit.
5. **Given** no heartbeat option, or a heartbeat older than 24 hours, **Then** `test_js_seen()` returns `good` with the label "Admin diagnostics heartbeat not recorded in the last 24 hours (expected until a ClickTrail admin screen is opened)" and the same `description` as on the base commit.
6. **Given** the weekly cron check with no cookie and no recent heartbeat, **Then** neither `clicutcl_cookie_seen` nor `clicutcl_js_seen` counts as recommended.

### Edge Cases

- **Cron**: `wp_cron_scheduled_check()` calls direct tests with no current user and keeps only the status counts. Service-backed tests must work there, which is why they call the unguarded `build()` (spec 040, Decisions) and why their output must be safe without a capability check. A cron run has no cookie and usually no recent heartbeat; the cookie and heartbeat tests return `good` there (FR-025). The form mapping test sets `skip_cron` because form inspection reads every form of each builder.
- **WordPress 6.5 to 6.8**: no Abilities API. Nothing in this slice needs it; the Info section reports `Abilities API: not available`.
- **No conversion recorded yet** (fresh install, low-traffic site): `clicutcl_capture_evidence` is `good` with "No conversions recorded yet"; nothing is reported as a fault until a conversion exists without campaign data (FR-026).
- **WooCommerce inactive**: the capture evidence test omits the order line; the coverage test stays unregistered, as today.
- **No supported form builder active**: `clicutcl_form_mapping` is `good` with a "no supported builder" label.
- **Server-side delivery off**: `clicutcl_delivery_backlog` is `good`; queue numbers are not shown as a problem.
- **040 classes missing** (a partial deploy): `add_tests()` and the Info section skip what needs them through `class_exists()`; legacy tests keep working, and `test_cache_conflicts()` falls back to `Setup_Detector::detect_caching()`.
- **Multisite**: results are those of the current site; no blog switch.
- **Translated site**: labels and sentences change; `test` keys, statuses, badge colour and `debug` values do not.
- **More than 5 integrations or caching layers to list**: the description lists the first 5 and a count of the rest.

## Requirements

### Service-backed tests

- **FR-001**: `add_tests()` MUST register five more direct tests: `clicutcl_capture_evidence`, `clicutcl_form_mapping`, `clicutcl_integration_evidence`, `clicutcl_consent_verification`, `clicutcl_delivery_backlog`, each only when its service class exists. No `async` test is added.
- **FR-002**: Each service-backed test MUST derive its status and wording only from the envelope of the one service named for it in plan.md. It MUST NOT read an option, a table, a constant or a detector itself.
- **FR-003**: Status MUST follow one rule over the finding codes the test considers (listed per test in plan.md): `critical` if any considered finding has severity `critical`; else `recommended` if any is `high` or `medium`; else `good`. A finding whose code the test does not list MUST NOT change the result.
- **FR-004**: Every result of every ClickTrail test (new and legacy) MUST have: `test` (string, equal to the registration key), `label` (string), `status` (`good | recommended | critical`), `badge` (`label` string, `color` string) and `description` (string).
- **FR-005**: Every service-backed description MUST end with exactly one of two fixed sentences, chosen by the state table in plan.md: the runtime sentence ("Seen on this site.") or the configuration sentence ("Based on settings and installed plugins; not yet seen on this site."). `inference` and `configuration` both map to the configuration sentence.
- **FR-006**: A statement backed only by a setting or by plugin detection MUST NOT use the runtime sentence. In particular `clicutcl_capture_evidence` uses it only when `data.attributed_conversion_seen` is true or an order-coverage window has `attributed > 0`.
- **FR-007**: `clicutcl_capture_evidence` MUST say what the evidence is in the site owner's terms: its description carries the fixed sentence "Campaign data means a source with a medium or campaign (from UTMs or an ad click)." and, on WooCommerce sites, the count of orders carrying a first-touch source or a click ID. It MUST NOT claim that a click ID specifically was observed, and it does not explain the storage limitation behind that; the limitation is stated in the runbook (see Known limitations).
- **FR-008**: `clicutcl_delivery_backlog` MUST raise `recommended` for `delivery.pending_past_retry_interval` only as the service reports it and MUST NOT perform or trigger a request, a requeue or a queue run.
- **FR-009**: A service call that throws MUST be caught (`\Throwable`); the test returns `recommended` with a fixed label and description and no exception text.
- **FR-010**: Within one request each service MUST be built at most once by `SiteHealth`.
- **FR-026**: When tracking health reports `storage_ready` true, `data.conversions_seen` false and no order-coverage window with `attributed > 0`, `clicutcl_capture_evidence` MUST return `good` with the label "No conversions recorded yet" and the configuration sentence, whatever findings the envelope carries. A site with no conversion at all has no fault to report. `recommended` is reserved for the state where a conversion is stored and none carries campaign data. This needs `data.conversions_seen` from spec 040 (see Review decisions).

### Debug information

- **FR-011**: `register()` MUST add a `debug_information` filter that adds one section keyed `clicktrail`, built from `Status_Service`, `Compatibility_Service` and `Delivery_Health_Service` only.
- **FR-012**: The section MUST have at most 30 fields (`SiteHealth::MAX_DEBUG_FIELDS`); the builder stops adding at the bound. The fixed field list is in plan.md.
- **FR-013**: Field values MUST be built from an allow-list of envelope fields. No envelope, finding context or array is passed through. Every string value is bounded to 200 characters and every list to 10 items.
- **FR-014**: The fields `delivery_endpoint_host` and `delivery_last_error` MUST have `private => true`. No other field may carry a host name or free-form text.
- **FR-015**: The section MUST NOT contain: a URL, a path or query string, a credential or its length, a visitor, session, event, order or user identifier, an IP address, a user agent, an e-mail address, a phone number, a form title, or a stored source, medium, campaign or landing path.
- **FR-016**: Each field MUST carry a `debug` string with a locale-independent form of the value (`true`, `false`, numbers, keys), so a copied report reads the same in every locale.
- **FR-017**: The section MUST be added only when `Services\Access::from_runtime()->check()` returns `true`; otherwise `$info` is returned unchanged. The callback never calls `wp_die()` or sends a response.
- **FR-018**: The callback MUST return `$info` with every other section untouched, and MUST return it unchanged when `$info` is not an array.

### Cache detection

- **FR-019**: `test_cache_conflicts()` MUST take its list from `Compatibility_Service` (`data.caching`) and contain no detection of its own. The two host labels are mapped back to the legacy wording by one constant.
- **FR-020**: For the layers the base commit detects, `status`, `label` and `description` MUST be byte-identical to the base commit. NitroPack, SiteGround Optimizer and W3 Total Cache are now reported; this change is stated in `changelog.txt`.

### Legacy tests

- **FR-021**: The five legacy tests without a `test` key MUST gain `test` and `badge`, because the shape test of User Story 4 fails on the base commit. Their `status`, `label` and `description` MUST NOT change for the pinned states, except as FR-025 states.
- **FR-022**: Values interpolated into a legacy description from an option or a resolver (`cookie_scope`, the resolved cookie domain, the fallback reason) MUST be escaped with `esc_html()` at the point of interpolation, because the Site Health template prints `description` unescaped and these results were not rendered before. If the test of User Story 4 scenario 3 passes on the base commit (the settings class already clamps the value), no production change is made for it and the test stays as a pin.
- **FR-023**: The AJAX heartbeat (`ajax_ping()`, the nonce, the option `clicutcl_sitehealth_status`) MUST NOT change.
- **FR-025**: Two legacy states MUST change `status` and `label` and nothing else. `test_cookie_seen()` with the attribution cookie absent returns `good` with the label "Attribution cookie not in this admin request (expected unless you arrived from a tagged link)"; both variants of its description (Consent Mode on, off) are kept. `test_js_seen()` with no heartbeat in the last 24 hours returns `good` with the label "Admin diagnostics heartbeat not recorded in the last 24 hours (expected until a ClickTrail admin screen is opened)"; its description is kept. Reason: the weekly cron run never carries a cookie, an administrator's own request rarely does, and the heartbeat only says whether somebody opened a ClickTrail admin screen, so `recommended` here is an item the operator cannot clear. After this slice neither test returns `recommended` or `critical` in any state. Both stay registered under their keys and registration labels. No other legacy status, label or description changes.

### Documentation

- **FR-024**: `docs/guides/OPERATIONS-RUNBOOK.md`, `docs/guides/SETTINGS-AND-ADMIN.md` (Site Health test list), `docs/reference/HOOKS-REFERENCE.md` and `changelog.txt` (Unreleased) MUST be updated in the same change.
  - `HOOKS-REFERENCE.md` gains one line for the core filter `debug_information` → `SiteHealth::add_debug_information` in its section on core hooks ClickTrail attaches to. If 041 has not merged and the section does not exist, this slice creates it. The edit does not depend on merge order and is not deferred to 048.
  - `changelog.txt` MUST carry a `Changed:` entry that names what a site owner sees after the upgrade: (a) five existing ClickTrail tests that were counted but not shown are now listed on the Site Health screen; (b) the Site Health counts change: five new tests on the screen, three of them in the weekly check behind the dashboard "Site Health Status" widget (the form and integrations tests are skipped in cron), and the cookie and heartbeat tests no longer count as "recommended" (FR-025); (c) the caching test now also reports NitroPack, SiteGround Optimizer and W3 Total Cache. The new tests and the Info section are `New:` entries.
  - `readme.txt` is not edited here (048 owns the `= 2.0.0 =` copy). The PR description hands 048 the user-facing wording: a Site Health line for the readme changelog and "Site Health shows additional ClickTrail checks" for the upgrade notice.

## Security Requirements

- **SEC-001** (capability): the Info section is built only for a caller that passes `Services\Access` (`manage_options`, or the WP-CLI runtime) (FR-017). The Site Health screens themselves are gated by core's `view_site_health_checks`. Direct tests also run from cron without a user, so their output is restricted by content instead: counts, statuses, and labels that come from plugin constants; no host, no error text, no stored value (FR-002, FR-015 applied to descriptions as well).
- **SEC-002** (credentials and PII): FR-013 to FR-015. Tested with the seeded markers of spec 040 on the section array and on the non-private text.
- **SEC-003** (bounded work): no query is added. Reads are those of the services (040 FR-018 to FR-021): one `Queue::get_stats()`, one `Conversions_Query::has_attributed_conversion()` and `integrations()`, the existence check behind `data.conversions_seen` (040, through `Conversions_Query`), the 5-minute cached order coverage, one `Form_Field_Connector::list_forms()`. Hard maxima of this slice: 30 debug fields, 200 characters per value, 10 items per list, 5 names per description. The row-walking services (`get-attribution-summary`, `list-conversions`) are never called.
- **SEC-004** (no arbitrary SQL or PHP): the slice takes no input. No request parameter, option value or stored string selects a service, a field, a callback or a query.
- **SEC-005** (untrusted stored data): attribution values and form titles never enter a test description or a debug field. Integration and caching labels shown come from `Setup_Detector` and `Form_Integration_Manager` constants, not from storage, and are still escaped. Integration keys found only in storage (`data.runtime_keys_unmatched`) are counted, not printed.
- **SEC-006** (output escaping): every envelope-derived value in a description passes `esc_html()`; descriptions contain no markup other than `<p>` written by this class.
- **SEC-007** (no outbound requests, no writes): no `wp_remote_*()`, no `update_option()`, no new option, transient, cron event, AJAX action or REST route. The only writes during a test are the reader markers spec 040 FR-022 lists.

## Backward Compatibility

- WordPress 6.5 and PHP 8.1 remain the minimums. `site_status_tests`, the `skip_cron` key (5.6), `debug_information` (5.2) and the field keys `label`, `value`, `debug`, `private` predate 6.5. No function newer than 6.5 is called; Abilities API presence is only reported, from the compatibility envelope.
- The six legacy test keys, their labels in `add_tests()` and their `status`, `label` and `description` are unchanged, with the exceptions stated in FR-020 (cache superset) and FR-025 (two states become `good` with a new label).
- Additive result keys: `test` and `badge` on five legacy results.
- **Visible change**: those five legacy tests are now listed on the Site Health screen. The screen gains the five new tests. The weekly cron check, which feeds the dashboard "Site Health Status" widget, gains three of them (`clicutcl_form_mapping` and, since the 2.0.0 release review, `clicutcl_integration_evidence` set `skip_cron`; the latter reads the distinct integration keys of every stored conversion, which no index covers). The cookie and heartbeat tests, which the cron check counted as "recommended" on almost every site, now count as `good` and are listed under passed tests, so the recommended count of a typical site drops by two before the new tests are added. The cache test reports three more layers (FR-020). All of this is in the `Changed:` changelog entry (FR-024).
- No option, table, column, cron event, REST route, AJAX action, setting or ClickTrail hook is added, renamed or removed. One core filter (`debug_information`) is newly attached to. `Admin::init()` and the boot sequence are not touched.

## Non-Goals

- Async tests, REST or AJAX test endpoints, outbound HTTP checks (the endpoint test stays in Diagnostics).
- New options, settings, filters or a toggle to hide tests.
- Any change to the AJAX heartbeat or to `assets/js/admin-sitehealth.js`.
- New SQL, or any change under `includes/Services/`, to `Conversions_Query`, `Setup_Detector` or `Order_Attribution_Coverage`.
- Moving the legacy tests' own logic (heartbeat, cookie, conversion semantics, FlyingPress, order coverage) into services.
- Rewording legacy labels or descriptions, or changing legacy statuses, other than the two states of FR-025. In particular no test is unregistered: `clicutcl_js_seen` stays (see Review decisions).
- A doctor test that merges everything into one result; repair proposals or action links that change settings (044).
- Version bump, readme copy (including the `= 2.0.0 =` changelog and upgrade notice lines about Site Health, which this slice hands to 048), `CODE-MAP.md` and `PLUGIN-OVERVIEW.md` (048).

## Known limitations

- **Click IDs are not observable in stored conversions.** `wp_clicutcl_touch_events` has no click-ID column and `Conversions_Query` selects none. Runtime evidence is therefore "a stored conversion carries a source with a medium or campaign" and, on WooCommerce, "orders carry a first-touch source or a click ID" (one combined count). The test is named for capture evidence, not for click IDs. Its description defines campaign data in the site owner's terms ("from UTMs or an ad click") and does not describe this internal limit; the runbook does. A click-ID-specific statement needs a stored signal and a query in their own slice.
- Form inspection covers the four builders of `Form_Field_Connector` and reads all their forms on each Site Health screen load (spec 040, Known limitations).
- The integrations evidence has no "last seen" time; "runtime-observed" means a conversion for that integration is stored, however old.
- **"No conversions recorded yet" depends on spec 040.** The state needs `data.conversions_seen` in the tracking-health envelope, which `specs/040-application-services/plan.md` did not list when this revision was written. T001 stops the slice if the merged 040 lacks it.
- The cookie and heartbeat tests are informational after FR-025: they never ask for action. A cookie that is not set for visitors is not detected by them (it never was, reliably); capture evidence and order coverage are the signals for that.
- The FlyingPress and heartbeat tests keep their own logic and their known caveats.

## Success Criteria

- **SC-001**: The legacy pin group of `SiteHealthServiceTestsTest` passes on the base (040 merged) and after the change with no edit between the two runs.
- **SC-002**: The service-backed, shape, cache-superset, legacy status-change (FR-025) and escaping cases of `SiteHealthServiceTestsTest` and all of `SiteHealthDebugInformationTest` fail on the base and pass after.
- **SC-003**: No seeded marker, URL, query string, e-mail address, identifier or attribution value appears in any test description or in the Info section; the endpoint host and the last error appear only in fields marked private.
- **SC-004**: Every result returned by every callback registered in `add_tests()` passes a PHP port of core's `validateIssueData()` rule (string `test`, `label`, `description`).
- **SC-005**: `FlyingPressDelayWarningTest`, `OrderAttributionCoverageTest`, `PurchaseTriggerSettingsTest` and `AdminAjaxAuthorizationTest` pass with zero edits; the rest of the suite, phpcs, PHPCompatibility, PHPStan and `npm run smoke` stay green.
- **SC-006**: `tools/qa/quality-ratchet.js` reports no growth: no new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, baseline entry, `ignoreErrors` rule or `markTestSkipped`.
- **SC-007**: `git diff --stat` shows only the files listed in plan.md.

## Review decisions

Findings of the PM, PO and security review of 2026-12-11 and what this spec did with each. This slice may edit only its own directory, so every change a finding asks of another spec is listed as a hand-over, not made here.

| Finding | Decision |
|---|---|
| Release copy misses 043's visible changes (PM, major) | **Applied** for 043: FR-024 now requires a `Changed:` changelog entry naming the newly listed tests, the count change and the three added cache layers (T030). **Hand-over to 048**: FR-031 needs a Site Health line in the `readme.txt` `= 2.0.0 =` changelog and "Site Health shows additional ClickTrail checks" in the upgrade notice; T031 puts the wording in the PR description. |
| `HOOKS-REFERENCE.md` deferred to 048 and dependent on merge order (PM, minor) | **Applied**: T031 edits the file in this slice and creates the core-hooks section if 041 has not merged. **Hand-over to 048**: remove the conditional `HOOKS-REFERENCE.md` clause from FR-034, plan.md line 354 and T047, and the 043 row of the hand-over table. |
| Cookie and heartbeat tests become visible false alarms (PO, major) | **Applied, with two choices.** (1) Heartbeat: of the two options offered, `good` with an informational label was taken and removal from `add_tests()` was **rejected**. `clicutcl_js_seen` reports the wp-admin diagnostics script, not front-end capture, so `clicutcl_capture_evidence` does not replace it; removing a registered key is a larger compatibility change than a status change; and 040 still reports `tracking.heartbeat_missing`. (2) "Pin the new statuses in the legacy pin group" was **adapted**: the pin group must pass on the base commit with no edit (SC-001), so it pins only the `description` of the two changed states, and the new `status` and `label` are asserted by separate cases that fail on base (T037). |
| `clicutcl_capture_evidence` is `recommended` on a site with no conversions (PO, major) | **Applied** for 043: state row, FR-026, US1 scenario 11. The row is placed before the rule, so the result is `good` even if the finding is present. **Hand-over to 040** (required, not optional): `get-tracking-health` must add `data.conversions_seen` (bool, any trusted row exists, through `Conversions_Query`) and raise `tracking.no_attributed_conversion` only when it is true and `attributed_conversion_seen` is false. `specs/040-application-services/plan.md` did not have the field on 2026-12-11. |
| Catalog asymmetry: give all ten operations both names (PO, major, all specs) | **No change needed here.** 043 calls service `build()` methods directly and names no ability or CLI path. `specs/040-application-services/plan.md` already closes the question (ten operations, ten ability names, ten CLI paths). The edits to 041, 042, 046, 047 and 048 belong to those specs. |
| Confusing wording (PO, minor) | **Applied**: label "Recent WooCommerce orders carry campaign data", the definition sentence "Campaign data means a source with a medium or campaign (from UTMs or an ad click).", and the basis sentences "Seen on this site." / "Based on settings and installed plugins; not yet seen on this site." The click-ID limitation moved from the description to the runbook. `debug` values stay locale-independent (FR-016). |

The security review raised no finding against this slice.
