# Feature Specification: Everest Forms adapter

**Feature Branch**: `028-everest-forms-adapter`

**Created**: 2026-12-09

**Status**: Implemented in the PR from branch `ccr-91ff6eaf-3k60n9-everest-forms-adapter` (#249), with the recommended defaults for both clarifications (FR-002: label or CSS class only, no suffixed meta key; FR-005: `$wpdb->insert` into `{prefix}evf_entrymeta` after a table check). Hooks and storage re-read from the Everest Forms 3.6.7 free source; runtime is unverified (no real Everest submission, builder UI, entry-screen display of the `ct_*` meta rows, Everest Forms Pro, or SC-003 evidence run). The six-case manifest stays `runtime_unverified`.

**Input**: GitHub issue [#249](https://github.com/vizuh/click-trail-handler/issues/249). ClickTrail has no Everest Forms adapter; `ADAPTER_PATTERNS` has no Everest entry (`includes/Intelligence/class-form-readiness-analyzer.php:34-45`), and neither `Form_Integration_Manager::PLATFORM_KEYS` (`includes/integrations/class-form-integration-manager.php:36-47`) nor `Setup_Detector::detect_forms()` (`includes/admin/class-setup-detector.php:81`) lists it.

## Everest Forms facts (free 3.6.7, source read only, runtime unverified)

- **Detection**: `final class EverestForms` (`includes/class-everest-forms.php:19`), constant `EVF_VERSION` (`:220`), `evf()` (`everest-forms.php:89`).
- **Submit entry points**: non-AJAX `EVF_Form_Task::listen_task()` on `wp` (`includes/class-evf-form-task.php:75`, `:97-110`); AJAX `EVF_AJAX::ajax_form_submission()` (`includes/class-evf-ajax.php:681-685`, `nopriv` registered at `:149-152`). Both pass only `$_POST['everest_forms']` through `evf_sanitize_entry()` into `do_task()` (`class-evf-form-task.php:108`, `:149`).
- **Hidden field in free**: `EVF_Field_Hidden` (`includes/fields/class-evf-field-hidden.php:14-39`; options label, `label_disable`, `default_value`, `css`, `meta`) is registered by `EVF_Forms_Features::form_fields()` (`includes/class-evf-forms-features.php:29-33`, `:84`, `:88`), loaded unconditionally (`includes/class-everest-forms.php:317`). It does not set `is_pro` (default `false`, `includes/abstracts/class-evf-form-fields.php:91`), so `evf_is_field_locked()` (`includes/evf-core-functions.php:4134-4146`) does not strip it at submit (`class-evf-form-task.php:207-213`). It renders `type="hidden"`, or `type="text"` on `?edit-entry` (`class-evf-field-hidden.php:85-100`).
- **How a field "named ct_lt_source" appears**: it cannot be named. Every input is `everest_forms[form_fields][<field id>]` (`includes/shortcodes/class-evf-shortcode-form.php:904`). The operator controls the label, the CSS class (applied to the field container, `:725-726`) and a meta key. The meta key defaults to the label plus a random 4-digit suffix (`evf_get_meta_key_field_option()`, `includes/evf-core-functions.php:1234-1250`), and the builder renders its input `readonly` by default (`includes/abstracts/class-evf-form-fields.php:309`). So a label `ct_lt_source` gives meta key `ct_lt_source_NNNN`.
- **Unknown POST keys**: `evf_sanitize_entry()` sanitizes only keys that match form fields and leaves others in place (`includes/evf-core-functions.php:4848-4850`); `do_task()` builds stored data only from `form_data['form_fields']` (`class-evf-form-task.php:576-622`), so unknown keys are never stored. Top-level POST keys outside `everest_forms[...]` (for example an Injector input `ct_gclid` or the `ct_fill_source` marker) never enter `$entry`, though the AJAX script serializes the whole form (`assets/js/frontend/ajax-submission.js:180`).
- **Server-side hooks after validation**: field validation (`:274-290`) and the error return (`:506-516`) and honeypot (`:519-530`) run first; then each field's `format()` fills `evf()->task->form_fields[ $id ] = { name, value, id, type, meta_key }` (`includes/abstracts/class-evf-form-fields.php:2983-3003`). Then:
  - filter `everest_forms_process_filter( $form_fields, $entry, $form_data )` (`class-evf-form-task.php:636`), commented as "where most addons should hook", after validation and formatting (`:633-635`). Only coupon validation (`:649-668`) and a final error check (`:713-722`) can still stop the submission after it.
  - action `everest_forms_process` (`:678`), filter `everest_forms_process_after_filter` (`:685`), then hidden-field smart tags resolved only from tags in the admin `default_value` (`:687-711`, `:2328-2342`).
  - action `everest_forms_process_complete( $form_fields, $entry, $form_data, $entry_id )` (`:805`) after the entry is saved and the email is sent (`:776`); `$form_data['id']` is the form ID.
- **Entry storage**: `entry_save()` (`:1477`) inserts into `{prefix}evf_entries` (`:1534`) and one `{prefix}evf_entrymeta` row per field with `meta_key = sanitize_key( field meta_key )`, only when the value is not empty (`:1571-1586`). It is skipped when the form setting `disabled_entries` is `'1'` (`:1481`) or `everest_forms_entry_save` returns false (`:1486`); `$entry_id` is then empty at `process_complete`. Akismet/CleanTalk mark `evf_spam_status = 'spam'` (`:549`, `:568`) and the entry is still stored with that status (`:1499`). Other hooks: `everest_forms_entry_save_data` (`:1492`), `everest_forms_entry_save_fields( $field, $form_data, $entry_id )` (`:1545`), `everest_forms_complete_entry_save` (`:1601`).
- **Entry meta API**: none found. A search of `includes/` and `src/` finds no public add/update entry meta function (only `evf_get_entry()`, `includes/evf-entry-functions.php:19`). Everest itself writes with `$wpdb->insert` (`:1586`).
- **Render**: hidden value is the admin `default_value` through smart tags (`class-evf-shortcode-form.php:860-875`); filters `everest_forms_field_properties_hidden` (`:879`) and `everest_forms_field_properties` (`:936`).

## User Scenarios & Testing

### User Story 1 - Lead keeps its click (Priority: P1)

**Acceptance Scenarios**:

1. **Given** Everest Forms active, a form with a Hidden field labelled `ct_gclid`, and Consent Mode allowing marketing, **When** a visitor lands with `?gclid=X` and submits, **Then** the entry's field stores `X`, the entry has a `ct_gclid` meta row, and one `form_submission` row is logged.
2. **Given** a form with no `ct_*` field, **Then** the submission is still logged and the entry still gets ClickTrail meta (as Formidable does, `includes/integrations/forms/class-formidable-adapter.php:250-300`).
3. **Given** the same entry processed twice (retried AJAX), **Then** one row and one dispatch; the second call writes only missing `ct_event_id` / `ct_lead_id`.

### User Story 2 - Cache and consent (Priority: P1)

**Acceptance Scenarios**:

1. **Given** a cached page, **Then** the form HTML has no attribution values, and the submit-time cookie decides each `ct_*` field; keys the cookie lacks are blank.
2. **Given** consent denied or withdrawn, **Then** every `ct_*` field is blank, no meta is written and nothing is logged.
3. **Given** no cookie, **Then** every `ct_*` field is blank (Everest inputs never carry the Injector marker).

### User Story 3 - No Everest, no change (Priority: P2)

**Acceptance Scenarios**:

1. **Given** Everest Forms is not active, **Then** no hook is registered and Diagnostics shows nothing new.

### Edge Cases

- Entries disabled for the form: log with no entry ID (best-effort dedupe, as CF7), write no meta.
- Spam status `spam`: no log, no meta (Forminator skips spam the same way, `class-forminator-adapter.php:38`).
- A field labelled `ct_gclid note` or `ct_company`: not a ClickTrail field; never rewritten.
- Admin edit of an entry (`?edit-entry`): no refresh, no log.
- A cookie value containing `{...}`: the inserted fields have an empty `default_value`, so `:687-711` substitutes nothing.

## Requirements

### Functional Requirements

- **FR-001**: `Everest_Forms_Adapter extends Abstract_Form_Adapter`; `is_active()` checks `EverestForms` or `EVF_VERSION`.
- **FR-002**: A ClickTrail field is a `hidden` field whose label is exactly `ct_<key>` or whose `css` contains the token `ct_<key>`, for a key in `Attribution_Provider::get_field_mapping()`, matched through `mapped_key()` (`class-abstract-form-adapter.php:614`). [NEEDS CLARIFICATION: also accept a meta key `ct_<key>` with a numeric suffix? Recommended default: no, because Everest adds a random suffix and the input is read-only, so the label is what operators can set.]
- **FR-003**: Refresh on `everest_forms_process_filter`: build `$posted` from the marked fields, call `resolve_submitted_attribution( $posted, false )` (`class-abstract-form-adapter.php:656`), write each result into `$form_fields[ $id ]['value']`. This runs before storage and before the email.
- **FR-004**: Log on `everest_forms_process_complete` through `log_submission( '<platform>', $form_id, $attribution, $identity, $entry_id )` (`:111`), which supplies `Claim_Lock` (`:137`) and `Dedup_Store` (`:146`) dedupe per `(form_id, entry_id)`. Attribution is the consented cookie payload overlaid by refreshed field values.
- **FR-005**: Entry meta is chosen by `entry_meta_to_write()` (`:302`) and includes `ct_event_id` / `ct_lead_id` from `entry_id_meta()` (`:279`). [NEEDS CLARIFICATION: how to write it without an Everest API? Recommended default: `$wpdb->insert` into `{prefix}evf_entrymeta` with the same three columns Everest uses at `:1580-1586`, after checking the table exists, on `process_complete`; whether Everest's entry screen shows these rows is unverified.]
- **FR-006**: No render fill by default. With `clicutcl_render_server_attribution_values` true, fill marked fields through `everest_forms_field_properties_hidden`.
- **FR-007**: Register in `Form_Integration_Manager::PLATFORM_KEYS` and its file map, `Setup_Detector::detect_forms()` (key `everest`), `ADAPTER_PATTERNS` (`'everest' => 'matching_fields'`), the Conflict Scan field check, and `form_capture.<platform>`.
- **FR-008**: Docs: `docs/reference/INTEGRATIONS.md` (Forms list and an Everest bullet with hooks and version), readmes (supported builders), `docs/architecture/CODE-MAP.md`.

## Success Criteria

- **SC-001**: PHPUnit with Everest-shaped fixtures covers submit-time refresh, consent blocked, no cookie, spam, entries disabled, duplicate call, and the no-Everest case.
- **SC-002**: A `tests/fixtures/form-runtime/v1/everest.json` manifest follows the existing ones (for example `formidable.json`), marked `runtime_unverified` until a real run.
- **SC-003**: Runtime evidence on Everest Forms 3.6.7 free (`tools/qa/e2e/EVIDENCE-*.md`): `?gclid=X` submit stores `X` in the entry; cached HTML has no values; denied consent stores none.

## Assumptions

- Everest Forms Pro was not read; it may add fields or hooks that change this.
- The free Hidden field is usable from source reading only; the builder UI was not run.
