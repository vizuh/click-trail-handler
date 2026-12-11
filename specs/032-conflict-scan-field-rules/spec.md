# Feature Specification: Conflict Scan form-field checks that run and agree with the adapters

**Feature Branch**: `ccr-91ff6eaf-3k60n9-conflict-scan-fields`

**Created**: 2026-12-09

**Status**: Implemented in the PR that adds this file. PHPUnit with stubbed builder APIs; not run against live Gravity Forms, Formidable, Forminator or WPForms installs.

**Input**: GitHub issue [#272](https://github.com/vizuh/click-trail-handler/issues/272).

## Context (`main` @ `619a4dc`)

`build_conflict_scan_report()` calls `check_form_attribution_fields()` on every scan (`includes/admin/traits/trait-admin-diagnostics-ajax.php:994`, `:1031`).

1. **The scan crashed on Gravity Forms, Formidable and Forminator sites.** The file is in `namespace CLICUTCL\Admin` and imports none of those plugins' classes, yet it calls `GFAPI::get_forms()` (`:1036`), `FrmForm::get_published_forms()` (`:1128`), `FrmField::get_all_for_form()` (`:1133`) and `Forminator_API::get_forms()` (`:1165`) unqualified. PHP resolves them to `CLICUTCL\Admin\GFAPI` and so on, which do not exist; the `class_exists( 'GFAPI' )` guards check the global names and pass. Functions fall back to the global namespace, so `wpforms()` worked. Before 1.15.0 this surfaced as "Conflict scan failed."; since #252 (1.15.0) it shows the PHP error. The Gravity Forms call dates from #92. This matches the WordPress.org report on a Gravity Forms site (#248).
2. **Gravity Forms rule mismatch.** The adapter fills a field only when it allows dynamic population and its parameter name is `ct_<key>` for a mapped key (`class-gravity-forms-adapter.php:188-212`). The scan checked the admin label, label and CSS class instead, so correct forms were flagged and label-only forms passed.
3. **WPForms rule mismatch.** The adapter needs a CSS token or label that is exactly a mapped `ct_<key>` (`class-wpforms-adapter.php:66-83`); the scan accepted any token starting with `ct_`.
4. **Invalid keys in hints.** The Gravity Forms, WPForms and Forminator hints, and the setup wizard's quick test (`class-setup-wizard.php:594`), name `ct_utm_source` / `ct_utm_medium`, which are not in `Attribution_Provider::get_field_mapping()`.

## User Scenarios & Testing

### User Story 1 - The scan runs on every supported builder (Priority: P1)

1. **Given** Gravity Forms, Formidable or Forminator is active, **When** the scan runs, **Then** it completes and returns findings instead of a PHP error.

### User Story 2 - A finding means the adapter will not fill the form (Priority: P1)

1. **Given** a Gravity Forms field with dynamic population on and parameter name `ct_lt_source`, **Then** no finding.
2. **Given** a Gravity Forms field whose only marker is the label `ct_lt_source`, or whose parameter name is the unmapped `ct_utm_source`, **Then** one finding.
3. **Given** a WPForms field with CSS class `ct_gclid`, **Then** no finding; **given** only `ct_utm_source`, **Then** one finding.

### User Story 3 - Hints name real keys and the real setting (Priority: P1)

1. **Given** any form-field finding, **Then** its detail names `ct_lt_source` (with `ct_ft_source`, `ct_gclid`) and never a `ct_utm_*` key, and says where the key goes in that builder.
2. **Given** the setup wizard's quick test, **Then** it tells the user to look for `ct_lt_source=test`.

## Requirements

- **FR-001**: Calls to third-party classes in the scan MUST be fully qualified (`\GFAPI`, `\FrmForm`, `\FrmField`, `\Forminator_API`).
- **FR-002**: `Gravity_Forms_Adapter::is_marked_field()` and `WPForms_Adapter::is_marked_field()` MUST expose the exact rule the fill path uses (Gravity Forms through one shared `marked_inputs()` helper), and the scan MUST call them, as it already does for Formidable.
- **FR-003**: The three hints and the wizard quick test MUST use mapped keys.
- **FR-004**: No change to what any adapter fills or stores.

## Success Criteria

- **SC-001**: `tests/unit/ConflictScanFormFieldsTest.php` covers US1-US3 with stubbed builder APIs; before the fix every scan case errors with "Class CLICUTCL\Admin\GFAPI not found".
- **SC-002**: Full PHPUnit, the JS suites and `composer run phpcs` stay green.
