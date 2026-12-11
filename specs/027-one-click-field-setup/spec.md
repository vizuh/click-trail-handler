# Feature Specification: One-click ct_* field setup for Gravity Forms, WPForms, Formidable and Forminator

**Feature Branch**: `027-one-click-field-setup`

**Created**: 2026-12-09

**Status**: Implemented in the PR for branch `ccr-91ff6eaf-3k60n9-one-click-fields` (US1, US2, US3; defaults taken for both clarifications: standard set as recommended in FR-002, WPForms Lite inserts nothing and shows the manual steps). Unverified: the Gravity Forms path (`GFAPI::get_form()`, `GF_Fields::create()`, `GFAPI::update_form()`; GF source not read), WPForms Pro rendering of the inserted Hidden field, and every builder at runtime (unit tests with stubbed APIs only; SC-003 runtime evidence not produced).

**Input**: GitHub issue [#247](https://github.com/vizuh/click-trail-handler/issues/247). Fluent Forms and Contact Form 7 get `ct_*` fields without setup; the four builders here need fields the operator adds by hand, and a missed field means a lead without attribution.

## Current behaviour (read from source)

- `Form_Readiness_Analyzer::ADAPTER_PATTERNS` marks `gravity`, `wpforms`, `formidable`, `forminator` (and `metform`, `sureforms`) as `matching_fields` (`includes/Intelligence/class-form-readiness-analyzer.php:34-45`).
- What each adapter treats as a ClickTrail field, for a key in `Attribution_Provider::get_field_mapping()` (`includes/Core/class-attribution-provider.php:348`):
  - Gravity Forms: a field with "Allow field to be populated dynamically" (`allowsPrepopulate`) whose parameter name (`inputName`, or an input's `name`) is `ct_<key>` (`includes/integrations/forms/class-gravity-forms-adapter.php:189-212`). A per-form Attribution Tracking switch exists (`class-gf-form-settings-tab.php:41-44`, `:118`).
  - WPForms: any field whose CSS Classes contain the token `ct_<key>`, or whose label is exactly `ct_<key>` (`class-wpforms-adapter.php:66-83`).
  - Formidable: a `hidden` field whose Field Key is `ct_<key>`, optionally with a numeric suffix, or whose label is exactly `ct_<key>` (`class-formidable-adapter.php:70-86`).
  - Forminator: a `hidden` field whose custom CSS class contains `ct_<key>`, whose label is `ct_<key>`, or whose Default value is Custom value `ct_<key>` (`class-forminator-adapter.php:102-127`, `:136-158`).
- Render stays empty unless `clicutcl_render_server_attribution_values` opts in (`Abstract_Form_Adapter::render_server_values_enabled()`, `class-abstract-form-adapter.php:576`; GF `class-gravity-forms-adapter.php:147-149`). Submit-time values come from `resolve_submitted_attribution()` (`:656`).
- The Conflict Scan check `check_form_attribution_fields()` (`includes/admin/traits/trait-admin-diagnostics-ajax.php:1031-1216`) uses the adapter rule for Formidable (`:1137`) and copies of it for WPForms and Forminator, but for Gravity Forms it looks at admin label, label and CSS class (`:1044-1052`), not `inputName`. A GF form whose fields carry only the `ct_<key>` parameter name, as the adapter needs, is reported as having no fields. Its GF, WPForms and Forminator hints name `ct_utm_source`, `ct_utm_medium` (`:1069`, `:1114`, `:1202`), which are not mapped keys (the mapping uses `ft_source`, `lt_source`, `class-attribution-provider.php:46-57`).

## Builder APIs (third-party source, read only)

| Builder | Version read | API to add a field to a saved form | Notes |
|---|---|---|---|
| Gravity Forms | not downloaded (licensed) | Unverified. `GFAPI::update_form()` is the likely candidate. | ClickTrail already calls `GFAPI::get_forms()` (`trait-admin-diagnostics-ajax.php:1036`). Field object shape must be verified against GF source before planning. |
| WPForms Lite | 2.0.5.3 | `wpforms()->form` is `WPForms_Form_Handler` (`src/WPForms.php:336`): `get()` (`includes/class-form.php:216`), `next_field_id()` (`:1233`), `update( $form_id, $data )` (`:671`), which checks `edit_form_single` (`:685-691`). | The `hidden` type exists in Lite (`src/Forms/Fields/Hidden/Field.php:26`) but is a Pro field: in Lite `filter_frontend_field_data()` returns an empty array, so it never renders (`src/Forms/Fields/Traits/ProField.php:440-457`). Lite has the `text` type (`includes/fields/class-text.php:27`) with a `css` option (`includes/fields/class-base.php:41`). |
| Formidable | 7.1.1 | `FrmFieldsHelper::setup_new_vars( 'hidden', $form_id )` (`classes/helpers/FrmFieldsHelper.php:30`), then `FrmField::create( $values )` (`classes/models/FrmField.php:485`). | `hidden` is a free type (`FrmField::field_selection()`, `:40`, `:86`). `create()` makes the field key unique across all forms (`:491-492`, `FrmAppHelper::get_unique_key()`), so a second form gets `ct_gclid2`, which the adapter accepts. `create()` can refuse placement (`:522`). |
| Forminator | 1.58.6 (plugin header; readme Stable tag says 1.58.4) | `Forminator_API::add_form_field( $form_id, 'hidden', $data, $wrapper )` (`library/class-api.php:686`). | No capability check inside (`:686-765`); the caller must check. The new element ID is `hidden-<count + 1>` (`:711-717`), which can collide when a lower-numbered hidden field was deleted (unverified at runtime). The Hidden field's default Default value is `user_ip` (`library/fields/hidden.php:88`). |

## User Scenarios & Testing

### User Story 1 - Connect one form (Priority: P1)

**Acceptance Scenarios**:

1. **Given** a Formidable form with no ClickTrail fields, **When** the operator clicks Connect for that form, **Then** one hidden field per key in the standard set is added to that form only, each matched by `Formidable_Adapter`.
2. **Given** the same for Gravity Forms, WPForms (Pro) and Forminator, **Then** each new field matches that adapter's rule above (GF: `allowsPrepopulate` and `inputName`; WPForms: `hidden` type and CSS class; Forminator: `hidden` type and custom CSS class).
3. **Given** a connected form, **Then** the page HTML carries empty `ct_*` values, and after a consented visit with `?gclid=X` a submission stores `gclid=X` in the entry's `ct_gclid` field.
4. **Given** forms that were not connected, **Then** they are byte-for-byte unchanged.

### User Story 2 - No duplicates (Priority: P1)

**Acceptance Scenarios**:

1. **Given** a form already connected, **When** Connect runs again, **Then** no field is added and the result says "already connected".
2. **Given** a form where the operator added `ct_gclid` by hand (any accepted marker: label, CSS class, field key, parameter name), **Then** Connect adds only the missing keys.
3. **Given** a WPForms field labelled `ct_gclid note`, **Then** it is not counted as `ct_gclid` and does not block adding `ct_gclid`.

### User Story 3 - Readiness sees connected forms (Priority: P2)

**Acceptance Scenarios**:

1. **Given** a connected form of any of the four builders, **Then** the Conflict Scan reports no "has no ct_* attribution fields" finding for it.
2. **Given** an unconnected form, **Then** its Conflict Scan finding offers the Connect action next to the edit link.

### Edge Cases

- WPForms Lite: a `hidden` field added through the API is not rendered (see table). [NEEDS CLARIFICATION: what does Connect do on WPForms Lite? Recommended default: do not insert fields on Lite; show the existing manual instructions (Single Line Text with the `ct_<key>` class, hidden by the site's CSS), because a visible text field on a live form is worse than none.]
- The builder's editor is open in another tab when Connect runs; a later save from that stale editor can remove the new fields. Connect re-reads the form before writing, and the result tells the operator to reload any open editor.
- Formidable refuses placement (`FrmField::create()` returns `false`): report which keys were not added; never leave a partial set without saying so.
- Forminator hidden ID collision: before adding, read the form's fields and stop if the computed `hidden-<n>` already exists.
- Forminator's default `user_ip`: the inserted field sets a Default value that is not a visitor identifier. Which value (for example Custom value `ct_<key>`, which the adapter already accepts and `protect_entry_fields()` handles, `class-forminator-adapter.php:249-269`) is a plan decision.
- GF per-form Attribution Tracking switch off: Connect adds fields but says the switch is off.
- Multisite: per site only; no network-wide action.

## Requirements

### Functional Requirements

- **FR-001**: The operator picks forms one at a time from a list in the Settings `forms` tab (`includes/admin/class-admin.php:374`), grouped by builder, showing connected / partly connected / not connected. There is no "connect all" and no automatic connection on activation or form creation.
- **FR-002**: The standard set is fixed in one PHP constant. [NEEDS CLARIFICATION: which keys? Recommended default: `ct_ft_source`, `ct_ft_medium`, `ct_ft_campaign`, `ct_ft_channel`, `ct_lt_source`, `ct_lt_medium`, `ct_lt_campaign`, `ct_lt_channel`, `ct_gclid`, `ct_fbclid`, `ct_msclkid`, all of which are in `get_field_mapping()`.]
- **FR-003**: "Already present" uses each adapter's own matcher, exposed as a public method (as `Formidable_Adapter::is_marked_field()` already is, `class-formidable-adapter.php:94`), so Connect, the adapter and the Conflict Scan share one rule per builder.
- **FR-004**: Inserted fields carry no default value that would render attribution, and Connect never enables `clicutcl_render_server_attribution_values`.
- **FR-005**: Connect requires `manage_options`, a nonce, and the builder's own capability where its API checks one (WPForms `edit_form_single`). It uses only the builder's public API from the table; for Gravity Forms the API is chosen only after it is verified in GF source.
- **FR-006**: The Conflict Scan Gravity Forms check uses the adapter rule (`inputName` with `allowsPrepopulate`), and the GF, WPForms and Forminator hints name mapped keys (`ct_lt_source`, `ct_gclid`).
- **FR-007**: No adapter submit or render path changes; connected forms go through the existing hooks.
- **FR-008**: Docs: `docs/reference/INTEGRATIONS.md` (Forms), `docs/guides/SETTINGS-AND-ADMIN.md` (Forms tab), readme FAQ lines that say "ClickTrail does not add the field for you" (`readme.txt:206`, WPForms answer).

### Key Entities

- **Form connection state**: derived on each read from the form's fields; ClickTrail stores no list of connected forms.

## Success Criteria

- **SC-001**: Unit tests per builder with fixture form arrays: empty form gets the full set, partial form gets only missing keys, connected form gets nothing.
- **SC-002**: `tests/unit/ConflictScanAjaxTest.php` covers a connected form of each builder (including a GF form matched only by `inputName`) with no missing-fields finding.
- **SC-003**: Runtime evidence (`tools/qa/e2e/EVIDENCE-*.md`) for at least Formidable 7.1.1 and Forminator 1.58.6 free: Connect, cached page HTML has empty `ct_*`, `?gclid=X` submission stores `X`.

## Assumptions

- Gravity Forms runtime and API are unverified until a licensed copy is read; GF may ship last.
- WPForms Pro was not read; the Pro `hidden` field is assumed to render as it does for the existing adapter.
- MetForm and SureForms are out of scope; Elementor Forms and Ninja Forms use hook storage and need no fields.
