# Feature Specification: JetFormBuilder and Kadence Blocks Forms adapters

**Feature Branch**: `Atroci/ct-jfb-kadence-adapters`

**Created**: 2026-12-09

**Status**: Implemented in the PR from branch `ccr-91ff6eaf-3k60n9-jfb-kadence-adapters` (US1-US3, FR-001 to FR-007, FR-009; hooks re-read against JetFormBuilder 3.6.8.4 and Kadence Blocks 3.9.3; FR-005 default taken: IDs only in `clicutcl_events`; US3.5 default taken: old Kadence Form block not supported; FR-008 not applicable, #247 not merged); unverified: SC-002 cached-page E2E and SC-003 live-install evidence for both plugins, whether either front-end posts `ct_fill_source`, JetFormBuilder reload (non-AJAX) and payment-gateway submits, Kadence Pro entries

**Input**: GitHub issue [#258](https://github.com/vizuh/click-trail-handler/issues/258) and its scoping comment (hooks read from Kadence Blocks 3.9.2 and JetFormBuilder 3.6.8.3, WordPress.org releases, against `main` @ `3b2f3ca`). The vendor hook names, file:line references and behaviour below come from that comment and were not re-read for this spec: unverified here. JetFormBuilder ships first (entry storage, clean hooks), Kadence second, as the comment recommends. Amelia, Bookly and Everest Forms (#249) are out of scope.

## Context (current ClickTrail contract, source-read)

- Adapters extend `Abstract_Form_Adapter` (`includes/integrations/forms/class-abstract-form-adapter.php`). The submit-time rule is `resolve_submitted_attribution( $posted, $marker )` (`:656-683`): consent blocked means every key blank; a readable cookie is authoritative and keys it lacks are blank; without a cookie, posted values survive only with `ct_fill_source=js`.
- `refresh_allowed()` (`:76-78`) is the same consent gate `log_submission()` applies (`:111-116`).
- `log_submission( $platform, $form_id, $attribution, $identity_input, $entry_id )` (`:111`) claims a key with `Claim_Lock` and checks `Dedup_Store`; with an entry ID the key is exact, without one it is a 10 s bucketed HMAC (`:84-110`). It returns `event_id`, `lead_id`, `duplicate`.
- `entry_meta_to_write()` (`:302-316`) gives the pairs to store on an entry, write-if-missing on a repeat.
- `mapped_key()` (`:614-621`) accepts only `ct_<key>` where `<key>` is in `Attribution_Provider::get_field_mapping()`; a visitor field such as `ct_company` is never touched.
- Rendered values are empty unless `clicutcl_render_server_attribution_values` opts in (`get_render_payload()`, `:585-593`).
- Reference pattern: Forminator refreshes values before storage (`refresh_prepared_data()`, `includes/integrations/forms/class-forminator-adapter.php:199-216`) and logs after (`on_submission()`, `:291-323`).
- Registration: `Form_Integration_Manager::PLATFORM_KEYS` and `$potential_adapters` (`includes/integrations/class-form-integration-manager.php:36-47`, `:81-92`); readiness pattern map `ADAPTER_PATTERNS` (`includes/Intelligence/class-form-readiness-analyzer.php:33-44`); fixtures in `tests/fixtures/form-readiness/v1/`.

## User Scenarios & Testing

### User Story 1 - JetFormBuilder lead carries attribution in email and record (Priority: P1)

A site owner adds Hidden fields named `ct_lt_source`, `ct_lt_campaign` and so on to a JetFormBuilder form with the Save Form Record action.

**Independent Test**: PHPUnit with stubs for `jet_fb_context()` and the three hooks.

**Acceptance Scenarios**:

1. **Given** a cookie with `lt_source=google`, **When** the form passes validation and `jet-form-builder/form-handler/before-send` fires, **Then** each `ct_*` field the form defines is set through `jet_fb_context()->update_request()` to the cookie value, so the email and the stored record both carry it.
2. **Given** a posted `ct_lt_source=visitor-a` from cached HTML and a cookie with `lt_source=bing`, **Then** the stored value is `bing`; a key the cookie lacks is stored blank.
3. **Given** `jet-form-builder/form-record/save-record-action` gives `$record_id = 42`, **Then** `log_submission( 'jetformbuilder', $form_id, $attribution, $identity, 42 )` runs once; a second call for record 42 returns `duplicate` and dispatches nothing.
4. **Given** a form without Save Form Record, **When** `after-send` fires with `$is_success` true, **Then** `log_submission()` runs with no entry ID (best-effort dedupe). With `$is_success` false, nothing is logged.
5. **Given** a form field named `ct_company`, **Then** it is never rewritten or blanked.

### User Story 2 - Consent denied blanks JetFormBuilder fields (Priority: P1)

**Acceptance Scenarios**:

1. **Given** consent is required and marketing is denied, **Then** every mapped `ct_*` field is set to empty before actions run, and no `form_submission` row is logged.
2. **Given** `ct_fill_source` is posted, **Then** it is removed from the request and never stored or mailed.

### User Story 3 - Kadence Advanced Form lead carries attribution in email (Priority: P2)

**Acceptance Scenarios**:

1. **Given** a Kadence Advanced Form with a Hidden field whose Field Name is `ct_lt_source`, **When** the `kadence_blocks_advanced_form_processed_fields` filter runs, **Then** the entry with `name => 'ct_lt_source'` gets the cookie value, and the email shows it.
2. **Given** the `ct_*` field was posted empty, so Kadence dropped it from the processed list, **Then** the filter adds it back for every `ct_*` Hidden field the form defines, with the cookie value or blank.
3. **Given** `kadence_blocks_advanced_form_submission` fires, **Then** `log_submission( 'kadence_forms', $form_id, ... )` runs with no entry ID (Kadence free has no entry storage).
4. **Given** consent is denied, **Then** every added or existing `ct_*` entry is blank and nothing is logged.
5. **Given** the old Kadence Form block, **Then** [NEEDS CLARIFICATION: it mails before its only hook `kadence_blocks_form_submission`, so values cannot reach the email. Recommended default: not supported; no hook registered; docs say to use the Advanced Form block].

### Edge Cases

- Cookie missing and no `ct_fill_source` posted: fields blank. Whether either plugin's front-end JS posts the marker the browser Injector adds is unverified (needs a live test); without it there is no cookie-less fallback.
- JetFormBuilder reload (non-AJAX) submits run on `wp_loaded`; the same hooks are expected to fire. Unverified.
- Kadence Pro entries: not handled; whatever Pro stores is what the processed-fields filter returned. Unverified.
- Both plugins can fill a hidden field from `?param=`, a shortcode or (JetFormBuilder) a rendered server value. Used on a `ct_*` field this puts one visitor's value into cached HTML. ClickTrail cannot stop it; the submit-time cookie rule overwrites the value, and docs must say not to use those options on `ct_*` fields (JetFormBuilder: "Render in HTML" off).

## Requirements

### Functional Requirements

- **FR-001**: `JetFormBuilder_Adapter` (platform key `jetformbuilder`) and `Kadence_Forms_Adapter` (platform key `kadence_forms`) extend `Abstract_Form_Adapter` and are added to `PLATFORM_KEYS` and `$potential_adapters`. `is_active()` checks a JetFormBuilder or Kadence Blocks class or function, never a folder name.
- **FR-002**: Field matching: a field whose name is exactly `ct_<key>` with `mapped_key()` non-null. Both get `matching_fields` in `ADAPTER_PATTERNS` and one v1 readiness fixture each.
- **FR-003**: Values come only from `resolve_submitted_attribution()`; no adapter reads `$_COOKIE` or the consent cookie itself.
- **FR-004**: Values are written before the provider sends mail or stores data: JetFormBuilder in `before-send`, Kadence in `processed_fields`. Logging happens after: JetFormBuilder in `save-record-action` (exact) or successful `after-send` (fallback, skipped when a record was saved), Kadence in `advanced_form_submission`.
- **FR-005**: `ct_event_id` / `ct_lead_id` storage on the JetFormBuilder record [NEEDS CLARIFICATION: no public API was found to add values to a record after save, and the record ID is not known in `before-send`. Recommended default: IDs live only in ClickTrail's events table for this release; revisit if a JetFormBuilder API is found].
- **FR-006**: Rendered HTML stays empty: neither adapter fills a value at render time unless `clicutcl_render_server_attribution_values` is on.
- **FR-007**: Identity candidates (email, phone) are passed to `log_submission()` from the submitted fields, as Forminator does.
- **FR-008**: If #247 (one-click field setup) is merged first, both plugins are added to it. Otherwise no setup UI.
- **FR-009**: Docs: `docs/reference/INTEGRATIONS.md` (adapter bullets, cache warning, support table), readme integration lists (`readme.txt`, `README.en.md`, `README.pt-BR.md`), all labelled source-present / runtime-unverified.

## Success Criteria

- **SC-001**: PHPUnit per adapter: fill from cookie, cached stale value replaced, missing key blanked, consent denied blanks and does not log, `ct_company` untouched, dedupe (exact for JetFormBuilder records, best-effort otherwise).
- **SC-002**: A cached-page check per adapter (`tools/qa/e2e/`): a page cached for visitor A with a unique UTM, submitted by visitor B, stores B's values, and the form HTML in the cache holds no `ct_*` value.
- **SC-003**: The label moves from runtime-unverified only after an `EVIDENCE-*.md` run on a real install of each plugin.

## Assumptions

- Hook names and payload shapes are those in the #258 scoping comment for the cited versions; the implementer re-reads them against the then-current release before coding.
- Kadence and Crocoblock directory listings are distribution work, not part of this change.
- Whether new JetFormBuilder forms include Save Form Record by default is unverified; the fallback in FR-004 covers both cases.
