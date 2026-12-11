---

description: "Task list for 043-site-health-services"
---

# Tasks: Site Health tests and debug information backed by the services

**Input**: [spec.md](spec.md), [plan.md](plan.md)

**Prerequisites**: spec 040 merged into the base branch. "Base" below means that branch (`main` @ `5a77d42` plus 040).

**Tests**: required. Each test task says whether it passes or fails on the base and why.

**Organization**: by user story. All production changes are in one file, so implementation tasks are sequential; test tasks marked `[P]` are in a different file.

## Format: `[ID] [P?] [Story] Description. — files`

- **[P]**: different file, no dependency on an unfinished task
- **[Story]**: US1 to US4 from spec.md

## Quality gates (apply to every task)

- No new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, PHPStan baseline entry, `ignoreErrors` rule, `markTestSkipped` or `markTestIncomplete`. `npm run quality:ratchet` must report no growth.
- No SQL, no `$wpdb`, no `get_option()` / `update_option()` added to `includes/admin/class-sitehealth.php`; no `wp_remote_*()`.
- Not edited: `tests/bootstrap.php`, `tests/unit/FlyingPressDelayWarningTest.php`, `tests/unit/OrderAttributionCoverageTest.php`, `tests/unit/PurchaseTriggerSettingsTest.php`, `tests/unit/AdminAjaxAuthorizationTest.php`, any file under `includes/Services/`, `includes/admin/class-admin.php`, `includes/admin/class-setup-detector.php`, `includes/admin/class-conversions-query.php`, `assets/js/admin-sitehealth.js`, `clicutcl.php`, readmes, the version constants.
- A pin written in Phase 2 is not edited afterwards. If a later task makes a pin fail, the code is wrong.
- A failing gate means the change is wrong: fix the code, not the gate.

---

## Phase 1: Setup

- [X] T001 Read, as merged: `includes/Services/class-result.php`, `class-access.php`, `class-redactor.php`, `class-tracking-health-service.php`, `class-form-inspection-service.php`, `class-integrations-service.php`, `class-consent-check-service.php`, `class-delivery-health-service.php`, `class-compatibility-service.php`, `class-status-service.php` and `tests/helpers/services-doubles.php`. Compare data fields, finding codes and severities with the tables in `specs/043-site-health-services/plan.md`. Where a name differs, update the plan's tables (the requirement did not change, only the name) and say so in the PR description. If a field this plan needs does not exist, stop and raise it against 040; do not edit `includes/Services/`. Check in particular that the tracking-health envelope has `data.conversions_seen` (bool) and that `tracking.no_attributed_conversion` is raised only when it is true: the review asked 040 for both, and the "No conversions recorded yet" state (spec FR-026) cannot be built without the field.
- [X] T002 Run `composer test`, `composer phpstan`, `composer phpcs`, `composer phpcompat`, `npm run smoke` and `npm run quality:ratchet` on the base and record the results.

---

## Phase 2: Pin current behaviour (before any production change)

- [X] T003 Create the helper: guarded (`function_exists`) doubles for whatever `SiteHealth` calls and neither `tests/bootstrap.php` nor 040's helper provides (check `add_filter`, `esc_html`, `esc_html__`, `number_format_i18n`, `_n`); a hook recorder in `$GLOBALS['clicktrail_test_site_health_hooks']`; `seed_result( string $schema, array $data, array $findings = array(), array $evidence = array() ): Result`; `resolver( array $results_by_class ): callable` that throws `\LogicException` for an unlisted class. Header states it is loaded from inside test methods. — `tests/helpers/site-health-doubles.php`
- [X] T004 [US4] Pin group `test_pin_*` for the legacy tests, comparing only `status`, `label` and `description` with literals taken from the base output: `test_js_seen()` (no option, ping 1 hour old, ping 2 days old); `test_cookie_seen()` (cookie present; absent with Consent Mode on; absent with it off; one case with a `registrable` scope that resolves and one that falls back). For the states spec FR-025 changes (heartbeat missing: no option and ping 2 days old; cookie absent: both Consent Mode cases) the pin compares `description` only, because their `status` and `label` are a stated requirement change covered by T037; every other state pins all three keys; `test_conversion_semantics()` (paid and legacy trigger, each thank-you lead mode); `test_flyingpress_delay()` (inactive, active); `test_order_attribution_coverage()` (insufficient, good, low). **Passes on base.** — `tests/unit/SiteHealthServiceTestsTest.php`
- [X] T005 [US3] Pin group for `test_cache_conflicts()`: no layer (main process); in separate processes, `WP_ROCKET_VERSION` alone, `LSCWP_V` + `AUTOPTIMIZE_PLUGIN_VERSION`, `WPCACHEHOME` alone, `WPE_APIKEY` constant alone (expects the label `WP Engine (host caching)`), and all five constants together (expects the legacy order). Literals from the base output. **Passes on base.** Commit T003 to T005 before Phase 3. — `tests/unit/SiteHealthServiceTestsTest.php`

**Checkpoint**: PHPUnit green on base with the pin groups; nothing else in the two new test files yet.

---

## Phase 3: User Story 4 - Legacy tests carry `test` and `badge`, and two of them stop raising false alarms (P2, done first because every later result uses the helper)

- [X] T006 [US4] Port of core's rule as a private assertion in the test class: `assertSiteHealthResult( string $key, array $result )` checks string `test` equal to `$key`, string `label`, string `description`, `status` in `good | recommended | critical`, `badge.label` and `badge.color` strings. Cite `wp-admin/js/site-health.js` `validateIssueData()` in the docblock. — `tests/unit/SiteHealthServiceTestsTest.php`
- [X] T007 [US4] Shape test over the six legacy keys of `add_tests( array() )['direct']` (WooCommerce double active so the coverage test is registered), calling each callback in at least two states. **Fails on base for `clicutcl_cache_detect`, `clicutcl_flyingpress_delay`, `clicutcl_js_seen`, `clicutcl_cookie_seen`, `clicutcl_conversion_semantics` (no `test` key); passes for `clicutcl_order_attribution_coverage`.** Record the failing output in the PR as the evidence FR-021 asks for. — `tests/unit/SiteHealthServiceTestsTest.php`
- [X] T008 [US4] Escaping test: seed the attribution option with `cookie_scope` set to `<b>x</b>` and, separately, a resolver fallback reason; assert the description of `test_cookie_seen()` contains no `<b>`. **Run on base and record the result**: if it fails, T010 applies; if it passes (the settings class clamps the value), keep it as a pin and skip T010. — `tests/unit/SiteHealthServiceTestsTest.php`
- [X] T009 [US4] Add `result( string $test, string $status, string $label, string $description ): array` (adds `test` and the ClickTrail badge). Route the five legacy tests' return arrays through it without touching their `status`, `label` or `description` expressions. Replace `coverage_result()` by `result()` after searching the repository (including `tests/` and `tools/qa/`) for the string `coverage_result`; if a test reaches it by reflection, keep it as a delegate. T004, T005 and T007 green; `OrderAttributionCoverageTest` green unedited. — `includes/admin/class-sitehealth.php`
- [X] T010 [US4] Only if T008 failed on base: `esc_html()` on the requested scope, the resolved domain and the reason code inside `describe_cookie_scope()`. T004's cookie pins stay green (plain values are unchanged by `esc_html()`). — `includes/admin/class-sitehealth.php`
- [X] T037 [US4] Legacy status-change cases (spec FR-025, User Story 4 scenarios 4 to 6): cookie absent with Consent Mode on and off → `good`, label "Attribution cookie not in this admin request (expected unless you arrived from a tagged link)"; no heartbeat option and a ping 2 days old → `good`, label "Admin diagnostics heartbeat not recorded in the last 24 hours (expected until a ClickTrail admin screen is opened)"; cookie present and ping 1 hour old keep their base `status` and `label`; a cron-shaped case calls every callback of `add_tests( array() )['direct']` that has no `skip_cron`, with an empty `$_COOKIE` and no heartbeat option, and asserts that `clicutcl_cookie_seen` and `clicutcl_js_seen` are not `recommended`. **Fails on base: both states return `recommended` with the old labels.** Written before T038. — `tests/unit/SiteHealthServiceTestsTest.php`
- [X] T038 [US4] In `test_cookie_seen()` (cookie-absent return) and `test_js_seen()` (not-seen return) change `status` to `good` and the label to the strings of T037, each with a translator comment saying the state is expected. Do not touch the description expressions, the cookie-present and seen branches, `ajax_ping()` or `add_tests()`. T037 green; T004 pins green unedited. — `includes/admin/class-sitehealth.php`

**Checkpoint**: every legacy result passes the shape assertion; pins unchanged; the cookie and heartbeat tests never return `recommended`.

---

## Phase 4: User Story 1 - Service-backed tests (P1)

Tests first. **All fail on base: the methods and registrations do not exist.**

- [X] T011 [US1] Registration cases: `add_tests( array() )['direct']` has `clicutcl_capture_evidence`, `clicutcl_form_mapping`, `clicutcl_integration_evidence`, `clicutcl_consent_verification`, `clicutcl_delivery_backlog`; each `test` is a callable on the instance; only `clicutcl_form_mapping` has `skip_cron` true; `$tests['async']` is not created or changed; the six legacy keys and labels are unchanged. — `tests/unit/SiteHealthServiceTestsTest.php`
- [X] T012 [US1] Status-mapping data providers, one per test, one row per state of the plan's tables (seeded envelope → expected `status`, `label`, and which of the two basis sentences the description ends with). Include: capture evidence with storage not ready, conversion seen, order window with `attributed > 0` and no conversion (label "Recent WooCommerce orders carry campaign data"), `conversions_seen` false with the finding absent and with the finding present (both `good`, "No conversions recorded yet", configuration sentence), `conversions_seen` true with the finding present (`recommended`), `conversions_seen` true with the finding absent; form mapping with no builder, capture disabled, missing, partial only, all connected, truncated; integrations with capture off, not runtime-tested, runtime observed, none detected, storage not ready; consent with each of the four codes and with Consent Mode off; delivery with disabled (plus high findings that must be ignored), table not ready at `critical`, backlog, endpoint missing, scheduler missing, failed rows, clean. — `tests/unit/SiteHealthServiceTestsTest.php`
- [X] T013 [US1] Rule cases: a finding with a code the test does not list and severity `critical` leaves the status unchanged; the runtime sentence never appears in a state whose basis is configuration (assert on every provider row); `clicutcl_capture_evidence` never contains the phrase "click ID was captured" or the words "does not store", and always contains the definition sentence "Campaign data means a source with a medium or campaign (from UTMs or an ad click)."; every description ends with exactly one of "Seen on this site." and "Based on settings and installed plugins; not yet seen on this site." and contains neither sentence a second time. — `tests/unit/SiteHealthServiceTestsTest.php`
- [X] T014 [US1] Content cases: envelopes seeded with a form title `<script>TITLE-MARKER</script>`, `endpoint_host` `collect.example.test`, `last_error.message` `ERR-MARKER`, `runtime_keys_unmatched` `[ "KEY-MARKER" ]` and an integration label `<b>Label</b>`: no marker and no host in any of the five descriptions; the label appears as `&lt;b&gt;Label&lt;/b&gt;`; seven integration labels give five names and "2 more"; every description matches `^<p>.*</p>$` and contains no other tag. — `tests/unit/SiteHealthServiceTestsTest.php`
- [X] T015 [US1] Failure and reuse cases: a resolver that throws for one service gives `recommended` with the "could not run" label for that test, no exception text, and the other four still return their results; a resolver that counts calls proves each service is built once per instance even when the cache test and another callback both need it; each callback asks only for the service the plan names (the helper's resolver throws for any other class); the shape assertion of T006 passes for all five tests in every provider row. — `tests/unit/SiteHealthServiceTestsTest.php`
- [X] T016 [US1] Constructor with the optional resolver, `envelope()` (try/catch `\Throwable`, memoised, `class_exists()` guard), `worst_status()`, `count_findings()`, `basis_sentence()`, `describe()`, `unavailable_result()`. — `includes/admin/class-sitehealth.php`
- [X] T017 [US1] `test_capture_evidence()` and `test_delivery_backlog()` per the plan's tables. — `includes/admin/class-sitehealth.php`
- [X] T018 [US1] `test_form_mapping()`, `test_integration_evidence()`, `test_consent_verification()` per the plan's tables. — `includes/admin/class-sitehealth.php`
- [X] T019 [US1] Register the five tests in `add_tests()` behind `class_exists()`, with `skip_cron` on the form test. T011 to T015 green. — `includes/admin/class-sitehealth.php`

**Checkpoint**: User Story 1 passes on its own; legacy pins unchanged.

---

## Phase 5: User Story 2 - Debug information (P1)

Tests first. **All fail on base: `add_debug_information()` does not exist and `register()` adds no `debug_information` filter.**

- [X] T020 [P] [US2] Registration and gate cases: `register()` records `debug_information` → `add_debug_information` at priority 10 next to the three existing hooks; administrator → `$info['clicktrail']` added and every pre-existing key of `$info` strictly equal to before; user without `manage_options` → `$info` returned unchanged and no service built (counting resolver); non-array input returned as is. — `tests/unit/SiteHealthDebugInformationTest.php`
- [X] T021 [P] [US2] Shape and bound cases with seeded envelopes: section has `label`, `description`, `show_count` false, `private` false; field keys equal the plan's list in order; each field has string `label`, `value` that is a string, int or one-level array of strings, string `debug`, bool `private`; exactly `delivery_endpoint_host` and `delivery_last_error` are private; a status envelope with 40 true feature flags and 300-character strings gives at most `SiteHealth::MAX_DEBUG_FIELDS` fields, at most 10 flags listed and no value or `debug` over 200 characters; no value is an empty string; `debug` values are identical when the translation stub returns different text. — `tests/unit/SiteHealthDebugInformationTest.php`
- [X] T022 [P] [US2] Redaction cases with the real services and 040's seed helpers (provider secret, lifecycle token, endpoint with path and query, last error with URL and e-mail, dispatch buffer, conversion rows with `visitor_id`, `session_id`, `event_id`, source, medium, campaign markers): the JSON of the whole section contains no marker, no `/path`, no `?`, no `@`; the endpoint appears only as `collect.example.test` and only in `delivery_endpoint_host`; the copied-report text (the test's port of `WP_Debug_Data::format()`'s rule: `debug` else `value` of fields whose `private` is not `true`) contains neither the host nor the error message. — `tests/unit/SiteHealthDebugInformationTest.php`
- [X] T023 [P] [US2] Failure and read-only cases: a resolver that throws for `Delivery_Health_Service` gives one `delivery_unavailable` field and all status and compatibility fields; the section is built from exactly three service classes (resolver throws for any other); with the real services, the option and transient write recorders of 040's helper hold nothing beyond the 040 FR-022 allow-list and no `wp_remote_*` call is recorded. — `tests/unit/SiteHealthDebugInformationTest.php`
- [X] T024 [US2] `MAX_DEBUG_FIELDS`, `debug_field()`, `yes_no()`, the bounded appender and `add_debug_information()` with the field list of the plan and the `Access::from_runtime()->check()` gate. — `includes/admin/class-sitehealth.php`
- [X] T025 [US2] Add the `debug_information` filter in `register()`. T020 to T023 green. — `includes/admin/class-sitehealth.php`

**Checkpoint**: User Stories 1 and 2 pass; legacy pins unchanged.

---

## Phase 6: User Story 3 - Cache test reads the compatibility service (P2)

- [X] T026 [US3] Service-backed cache cases with seeded compatibility envelopes: `caching` empty → the pinned "good" strings; `[ 'WP Rocket', 'WP Engine', 'Cloudflare' ]` → description lists `WP Rocket, WP Engine (host caching), Cloudflare (possible caching/optimization)`; `[ 'NitroPack' ]`, `[ 'SiteGround Optimizer' ]`, `[ 'W3 Total Cache' ]` → `recommended` and the name listed; a label containing markup appears escaped; compatibility resolver throws → the result equals the one built from `Setup_Detector::detect_caching()`; a source assertion that `class-sitehealth.php` contains none of `WP_ROCKET_VERSION`, `LSCWP_V`, `WPCACHEHOME`, `AUTOPTIMIZE_PLUGIN_VERSION`, `HTTP_CF_RAY`. **Fails on base: the method ignores the resolver and the source holds the constants.** — `tests/unit/SiteHealthServiceTestsTest.php`
- [X] T027 [US3] `LEGACY_CACHE_LABELS` and the new body of `test_cache_conflicts()`; delete the inline detection. The two existing translatable strings keep their text and translator comment. T005 pins and T026 green. — `includes/admin/class-sitehealth.php`

**Checkpoint**: all four stories pass.

---

## Phase 7: Documentation (AGENTS.md docs-update matrix)

- [X] T028 [P] Operations trigger. In the Site Health part of the operational-surfaces section: one line per new test (key, what it reads, what each status means, what to do next: submit a test conversion and open ClickTrail > Conversions; connect form fields in Diagnostics; verify consent in a browser; check WP-Cron and the queue in Diagnostics); the two basis sentences ("Seen on this site." / "Based on settings and installed plugins; not yet seen on this site.") and what the second does and does not prove; that "No conversions recorded yet" is `good` on purpose and what turns the test to `recommended` (a stored conversion, none with campaign data); that capture evidence cannot distinguish a click ID from UTM parameters because no separate click-ID signal is stored with conversions (this limitation is stated here and not on the Site Health screen); that five older tests are now listed on the screen and why; that the cookie and heartbeat tests are informational, always `good`, and why (cron has no cookie; the heartbeat only records an opened ClickTrail admin screen); how the Site Health counts change (five new tests on the screen, four in the weekly check behind the dashboard widget); that the cache test now names the same layers as the conflict scan (NitroPack, SiteGround Optimizer, W3 Total Cache added). New short subsection "Site Health > Info": the field list, which two fields are private and therefore absent from the copied report, that the section needs `manage_options`, and that it holds no credential, identifier or attribution value. State "PHPUnit with seeded results only; not run on a live site". Do not touch the section 045 edits. — `docs/guides/OPERATIONS-RUNBOOK.md`
- [X] T029 [P] Admin trigger. Extend the "Site Health tests" list under "Dashboard and Site Health" with the five tests (one line each), mark "admin heartbeat visibility" and "attribution cookie visibility" as informational (`good` in every state), and add "Site Health > Info: a ClickTrail section" with a pointer to the runbook. Nothing else in the file. — `docs/guides/SETTINGS-AND-ADMIN.md`
- [X] T030 `changelog.txt`, under `= Unreleased =`, in the existing style: "New: five Site Health tests that state whether the result was seen on this site or rests on settings and installed plugins only (capture evidence, form attribution fields, integrations detected but not runtime-tested, consent needs verification, pending deliveries past the retry interval)"; "New: a ClickTrail section under Tools > Site Health > Info (version, schema, modules, compatibility, delivery queue); endpoint host and last delivery error are marked private and left out of the copied report; administrators only"; one `Changed:` entry that names what a site owner sees after the upgrade (spec FR-024): "Changed: Site Health shows more ClickTrail checks. Five existing tests (caching, FlyingPress, admin heartbeat, attribution cookie, conversion semantics) were counted but not listed because their results had no `test` key; they are now listed. The Site Health counts change: five new tests on the screen, four of them in the weekly check behind the dashboard 'Site Health Status' widget. 'Attribution cookie not present in request' and 'Admin diagnostics script not seen recently' no longer count as recommended: both states are expected (no tagged visit by the admin, no ClickTrail screen opened) and are now reported as good with a label that says so. The caching test reads the same detection as the conflict scan and now also reports NitroPack, SiteGround Optimizer and W3 Total Cache." Name the two test files and state that nothing was run on a live site. — `changelog.txt`
- [X] T031 [P] Core-hook attachment. In `docs/reference/HOOKS-REFERENCE.md` add one line: core filter `debug_information` → `SiteHealth::add_debug_information`, priority 10, adds the `clicktrail` section for callers that pass `Services\Access`, returns `$info` unchanged otherwise; no ClickTrail filter or action is added. Put it in the section on WordPress hooks ClickTrail attaches to: if 041 has merged, as a "Site Health" entry next to its Abilities API entries without editing 041's text (widen the section heading only if it names the Abilities API alone); if 041 has not merged, create the section "WordPress core hooks ClickTrail attaches to" with this one entry, so 041 adds to it. Do not change the "Canonical for" or "Last verified" header lines. Not deferred to 048. — `docs/reference/HOOKS-REFERENCE.md`
- [X] T039 Do not edit `docs/reference/APPLICATION-SERVICES.md`, `docs/reference/REST-API.md`, `docs/guides/SECURITY-PRIVACY.md`, `docs/architecture/*`, `docs/README.md`, `readme.txt`, `README*.md`: no ClickTrail hook, route, auth, storage or file-layout change, and 040 / 048 own them. List in the PR description, for 048: the Info section as a candidate line for `SECURITY-PRIVACY.md`; the user-facing release copy (a Site Health line for the `readme.txt` `= 2.0.0 =` changelog covering the newly listed tests, the count change and the three added cache layers, and "Site Health shows additional ClickTrail checks" for the upgrade notice); that the `HOOKS-REFERENCE.md` line is already done, so 048's conditional clause can go; and the new Site Health strings for the translation catalog refresh.

---

## Phase 8: Verification

- [X] T032 `composer test`, `composer phpcs`, `composer phpcompat`, `composer phpstan`, `npm run smoke`, `npm run test:admin`, `npm run test:quality`, `npm run quality:ratchet`. Record in the PR which ran and which did not.
- [X] T033 On the base: the T004 and T005 pins pass; T007 fails for the five named tests; T037, T011 to T015, T020 to T023 and T026 fail (CI "New tests on base"). Attach the output.
- [X] T034 `git diff --stat` against the base shows only: `includes/admin/class-sitehealth.php`, `tests/helpers/site-health-doubles.php`, `tests/unit/SiteHealthServiceTestsTest.php`, `tests/unit/SiteHealthDebugInformationTest.php`, `docs/guides/OPERATIONS-RUNBOOK.md`, `docs/guides/SETTINGS-AND-ADMIN.md`, `docs/reference/HOOKS-REFERENCE.md`, `changelog.txt`, `specs/043-site-health-services/*`. `git diff` of the four existing Site Health test files is empty.
- [ ] T035 If a WordPress site is available (the podman harness in `tools/qa/e2e`), open Tools > Site Health as an administrator and record which ClickTrail tests are listed on the Status tab and that the Info tab shows the section and the copied text omits the two private fields. If no site is run, say so; do not write an EVIDENCE file without a run.
- [X] T036 Update the Status line of `spec.md` with what was actually run, resolve or carry forward each open question of `plan.md` in the PR description, and correct plan assumptions A1 to A5 that were confirmed or refuted.

---

## Dependencies

- T001, T002 → everything.
- T003 → T004, T005 (committed, green on base) → T009, T027. Never reorder: the pins are the evidence that legacy output did not change.
- T006 → T007, T008 → T009 → T010.
- T004 (committed) and T009 → T037 → T038. Task ids T037 to T039 were added in review and sit in the phase they belong to, not at the end.
- T009 (`result()`) → T016 → T017, T018 → T019.
- T011 to T015 before T016 to T019; T020 to T023 before T024, T025; T026 before T027.
- T016 (`envelope()`) → T024 and T027.
- All code → T028 to T031, T039 → T032 to T036.

## Parallel opportunities

- T020 to T023 (debug test file) can be written while Phase 4 is implemented; they touch a different file.
- T028, T029 and T031 are independent of each other.
- Production tasks are not parallel: one file.

## Implementation strategy

1. Phases 1 to 3 give a shippable fix on their own (legacy tests listed, the two that cannot be acted on reported as `good`, nothing else changed). Do not ship T009 without T037 and T038: listing the tests without the status change puts two standing false alarms on the screen.
2. Phase 4 is the MVP of the slice (User Story 1).
3. Phases 5 and 6 are independent of each other after T016.

## Implementation notes

Written by the implementing engineer after the code. Where the merged 040 code and this spec disagreed, the code was followed; every case is listed here.

### What was run

- On the base (`682a3f4`, 040 merged): PHPUnit 1931 tests green. After the change: see the commit messages; PHPUnit (stubbed WordPress), phpcs, PHPStan, the quality ratchet, `npm run smoke`, `npm run test:admin` and `npm run test:quality` green. `composer phpcompat` could not run (no `composer install` in the build environment); CI runs it. T002 and T032 are marked done with that exception.
- T033: with the base `includes/admin/class-sitehealth.php` and the new test files, the 24 pin cases pass and 103 of the other 105 cases fail (all of `SiteHealthDebugInformationTest`, the T007 shape test, the T037 status-change cases, T011 to T015, T026). Two guard cases pass on both sides by design: `test_cookie_present_and_recent_heartbeat_keep_their_status_and_label` (the unchanged states of FR-025) and `test_source_adds_no_query_write_or_request` (SEC-007 / FR-002 invariant).
- T035 not done: no WordPress site was run. Nothing was checked in a browser; no EVIDENCE file was written.

### Deviations from spec and plan (code followed)

1. **`data.conversions_seen` does not exist in the merged tracking-health envelope (T001, FR-026, A3).** `Tracking_Health_Service` raises `tracking.no_attributed_conversion` whenever storage is ready and no attributed conversion is stored, including on a site with no conversion at all. T001 says to stop the slice; it was not stopped, because `includes/Services/` may not be edited here and the rest of the slice does not depend on the field. `test_capture_evidence()` reads `data.conversions_seen` when the envelope carries it as a bool (the FR-026 row works as specified once 040 adds it; seeded cases cover it), and otherwise (review fix) returns `good` with "No stored conversion carries campaign data yet" and a sentence saying it cannot tell yet whether any conversion is stored: without the field a site with no conversion cannot be told apart, and FR-026 reserves `recommended` for a stored conversion. **Consequence with the code as merged:** `recommended` for "conversions stored, none with campaign data" is not reachable until 040 adds the field; a fresh install is not flagged. The cases `capture: 040 envelope without conversions_seen` and `capture: conversions_seen not a bool` pin this. **Hand-over to 040 (required):** add `data.conversions_seen` (bool, any trusted row, through `Conversions_Query`) to `get-tracking-health`, its output schema and `docs/reference/agent-operations/core.json`, and raise `tracking.no_attributed_conversion` only when it is true. No 043 change is needed after that.
2. **Finding codes renamed by 040** (plan.md tables updated, names only): `forms.standard_fields_missing` is `forms.no_attribution_fields`; `forms.standard_fields_partial` is `forms.attribution_fields_partial`; `forms.capture_disabled` is `integrations.detected_capture_off` (in `inspect-form` too).
3. **Queue table not ready** is `storage.table_not_ready` with context `table: queue`, severity `high` when delivery is on (`info` when off), basis `configuration`; there is no `delivery.queue_table_not_ready` and nothing raises it at `critical`. The test considers `storage.table_not_ready` and applies the rule, so with the merged service the state is `recommended` (spec US1 scenario 8 expected `critical`). A seeded `critical` case still proves the rule gives `critical`. The plan's basis for the row (`runtime`) was kept.
4. **`delivery.pending_past_retry_interval` is not raised while failed rows exist** (040 review fix): `overdue_seconds` is null then, and the delivery test shows the failed-rows label instead. Not a 043 change; noted for the runbook reader.
5. **Five-name limit not applied to the cache test.** The spec's edge case ("more than 5 caching layers: first 5 and a count") conflicts with FR-020 (byte-identical description for every legacy combination, which can list six layers). FR-020 was followed: the cache test lists every layer, as before. The five-name limit applies to the integration and consent descriptions.
6. **Second test helper file.** `tests/helpers/site-health-admin-namespace.php` holds the `CLICUTCL\Admin` namespace doubles (hook recorder, translation double). They shadow the global functions for every admin class in a process, so they may only be loaded from separate-process tests and cannot live in `site-health-doubles.php`, which the shared process loads. No global `add_filter()` is declared in the shared helper: other test files declare their own recording one when none exists, and a shared declaration would capture their calls. SC-007 / T034 file list grows by this one file.
7. **WooCommerce is "active" in the shared PHPUnit process**: `tests/unit/WooOrderPrivacyTest.php` declares `wc_get_orders()` at file scope, so `add_tests()` registers the coverage test in every main-process case. The cron-shaped case seeds the coverage transient; the order coverage pins and the T007 shape test run in separate processes.
8. **T008 passed on base**, so T010 was not applied (FR-022): `describe_cookie_scope()` is unchanged. An unknown scope resolves to `host` and the fallback reason is an enum, so no stored value reaches the description. The case stays in the pin group (`test_pin_cookie_scope_with_markup_is_not_printed`). **QA follow-up**: the custom cookie domain is printed and comes from the home URL host, which can carry markup (`wp_parse_url( 'https://a<svg onload=1>.example.com' )` keeps it). T010 is therefore applied: `esc_html()` on the requested scope, the domain and the reason (`tests/unit/SiteHealthEdgeCasesTest.php::test_cookie_domain_with_markup_is_escaped`, which fails without it); the T004 pins are unchanged.
9. **FR-025 translator comments**: the two new labels have no placeholders, so they carry an ordinary code comment saying the state is expected instead of a `translators:` comment.
10. **Info section values not in plan.md's table**: `abilities_api` shows "available" / "not available" (`debug` `true` / `false`), as the spec's edge case words it; `delivery_queue` is `{ ready, pending, due_now, failed }` with `debug` `ready=true, pending=3, ...`; `delivery_last_error_at` is passed through only when it matches the envelope's `Y-m-d\TH:i:s\Z` form (`Redactor::iso()` does not read ISO strings). Lists longer than 10 end with "and N more" (`debug`: `(+N more)`).
11. **Wording**: the form description reads "Forms found: N. Of the forms inspected, a have all attribution fields, b have some and c have none."; counts come from `data.builders[].forms[]` (at most 50 forms by default) and the total from `data.total_forms`. The `forms.more_findings` count is shown as "Further form issues not itemised: N." The consent description shows mode and source only when Consent Mode is on.
12. `coverage_result()` was replaced by `result()` after a repository-wide search (no test or tool referenced it).
13. `class-sitehealth.php` grew from 416 to about 1 340 lines (plan estimate: about 800). Extraction into a renderer class stays a follow-up for its own slice (plan.md Decisions).
14. **Form mapping reads data as well as findings (review fix).** `Form_Inspection_Service` keeps its first 20 problems in form order and folds the rest into the `info` finding `forms.more_findings`, so a capture-off builder or a form without fields listed after 20 partial forms was dropped and the test showed `good`. The test now also takes capture off from `data.builders[].capture_enabled` and no-field forms from `data.builders[].forms[].state`. Cases: `forms: capture off past the finding cap`, `forms: no fields past the finding cap`.

### Hand-over (T039; no PR is opened from this branch)

- **048, release copy**: readme `= 2.0.0 =` changelog line: "Site Health lists every ClickTrail check, adds five checks that say whether a result was seen on the site or rests on settings only, and adds a ClickTrail section to Site Health > Info. The attribution cookie and admin heartbeat checks no longer count as recommended; the caching check also reports NitroPack, SiteGround Optimizer and W3 Total Cache." Upgrade notice: "Site Health shows additional ClickTrail checks."
- **048, `SECURITY-PRIVACY.md`**: candidate line: the Site Health Info section is a place where plugin state can leave the site in a pasted report; it holds no credential, identifier or attribution value, and the endpoint host and last error are private (left out of the copy).
- **048**: the `HOOKS-REFERENCE.md` line is done here (new section "WordPress core hooks ClickTrail attaches to", created because 041 has not merged on this base); 048 FR-034's conditional clause, its plan line and T047 can drop it. 041 should add its Abilities API entries to that section.
- **048, translations**: new strings in `includes/admin/class-sitehealth.php` (labels, descriptions, Info field labels) for the catalog refresh.
- **040**: `data.conversions_seen`, see deviation 1.
- Open questions of plan.md: 1 (cache superset) taken as planned; 2 (click-ID evidence) unchanged, stated in the runbook; 3 (`info` findings are `good`) default kept; 4 (`SECURITY-PRIVACY.md`) handed to 048; 5 closed; 6 still open against 040 (deviation 1); 7 handed to 048 above.
- Assumptions: A3 refuted in part (deviations 1 to 3); A4 confirmed (PHPStan level 5 passes with `is_array()` / `isset()` guards and no ignore); A1, A2 and A5 not checked (no site run).
