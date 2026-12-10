# Feature Specification: `ct_channel` and `ct_source_summary` on every form

**Feature Branch**: `Atroci/ct-source-summary`

**Created**: 2026-12-09

**Status**: Implemented in the PR for branch `ccr-91ff6eaf-3k60n9-source-summary-field` (closes #259); defaults used: last touch (FR-004), no new labels (FR-006). Unverified: no E2E run shows the summary in a stored entry or an email (SC-004); Gravity Forms and Elementor Pro are licensed and not run; JS/PHP parity for paid mediums without a click ID depends on #266.

**Input**: GitHub issue [#259](https://github.com/vizuh/click-trail-handler/issues/259). Depends on resolver parity: open PR [#266](https://github.com/vizuh/click-trail-handler/pull/266) (branch `Atroci/ct-r3-1-gf-paid-medium`, spec `022-gf-paid-medium-channel`) adds the paid-medium step to the PHP resolver. This spec does not re-specify classification rules. Related to #247 (field setup), separate change.

## Context (current behaviour, source-read)

- The browser classifier `resolveChannelLabel()` (`assets/js/clicutcl-attribution.js:553-623`) sets `channel` on each touch (`:2715`, `:2725`), stored as `ft_channel` / `lt_channel`. No-signal visits are `Unknown` (`:622`); there is no `Direct` or `Referral` label.
- `Gf_Channel_Resolver::resolve( $payload, $referrer, $current_host )` (`includes/integrations/forms/class-gf-channel-resolver.php:140-283`) mirrors it, but on `main` lacks the JS paid-medium step (`clicutcl-attribution.js:579`); #266 adds it. Its `$has()` reads top-level or `ft_` keys only (`:141-143`).
- Only Gravity Forms derives a channel: when the cookie lacks `ft_channel` / `lt_channel` it calls the resolver with an empty referrer, applies `clicutcl_gf_channel_label`, and falls back to `Unknown` (`includes/integrations/forms/class-gravity-forms-adapter.php:267-298`, `:324-331`).
- `Attribution_Provider::get_field_mapping()` (`includes/Core/class-attribution-provider.php:348-387`) already includes `ft_channel` and `lt_channel` (via `TOUCH_FIELDS`, `:46-57`), but not `channel` or `source_summary`. So a field named `ct_channel` or `ct_source_summary` is treated as a visitor field and never touched (`mapped_key()`, `includes/integrations/forms/class-abstract-form-adapter.php:614-621`).
- All adapters take values from `resolve_submitted_attribution()` (`class-abstract-form-adapter.php:656-683`), which blanks every key when `refresh_allowed()` is false (`:76-78`).
- `lt_landing_page` holds the full redacted `location.href` (`clicutcl-attribution.js:2597`; server redaction `class-attribution-provider.php:311-313`).
- Cache rule: `ct_*` fields render empty unless `clicutcl_render_server_attribution_values` opts in (`docs/reference/INTEGRATIONS.md:263-272`, "Cache and visitor boundary").

## User Scenarios & Testing

### User Story 1 - Lead source in a notification email on any builder (Priority: P1)

A Forminator site owner adds one Hidden field `ct_source_summary` and puts it in the admin email.

**Independent Test**: PHPUnit on the shared derivation plus one fill test per adapter.

**Acceptance Scenarios**:

1. **Given** a cookie with `lt_channel=Google Ads`, `lt_campaign=spring-sale`, `lt_landing_page=https://example.com/landing?gclid=x`, **When** the form is submitted, **Then** `ct_source_summary` is `Google Ads / spring-sale / /landing` and `ct_channel` is `Google Ads`.
2. **Given** `lt_channel=Google Organic`, no campaign, landing `https://example.com/blog/post/`, **Then** the summary is `Google Organic / (not set) / /blog/post/`.
3. **Given** a cookie with touch data but no `lt_channel` (cached page, old cookie), **Then** `ct_channel` comes from the PHP resolver given the payload and `lt_referrer`, and the summary uses it.
4. **Given** no attribution cookie, **Then** both fields are empty, even if the form posted a value or `ct_fill_source=js`.

### User Story 2 - Consent and cache safety (Priority: P1)

**Acceptance Scenarios**:

1. **Given** consent is required and marketing is denied, **Then** both fields are empty in the stored entry and the email.
2. **Given** a page cached for visitor A, **Then** its HTML holds empty `ct_channel` and `ct_source_summary`, and visitor B's submit stores B's values.
3. **Given** `clicutcl_render_server_attribution_values` is on, **Then** the two derived fields still render empty: they exist only at submit time.

### User Story 3 - Same label in browser and server (Priority: P2)

**Acceptance Scenarios**:

1. **Given** every case in `tests/fixtures/ai-channel/cases.json` plus the paid-medium cases from #266, **Then** `resolveChannelLabel()` and `Gf_Channel_Resolver::resolve()` return the same label.

### Edge Cases

- Landing page with only a host: path is `/`. Unparsable value: path slot is `(not set)`.
- A value containing ` / ` (campaign named `a / b`) is kept as is; the summary is for people, not for parsing.
- Summary longer than 255 bytes is cut at 255 bytes without splitting a multibyte character, as `cap_value()` does (`class-abstract-form-adapter.php:631-644`).
- Gravity Forms: `ct_channel` uses the same value the adapter already stores as `ct_lt_channel`, including the `clicutcl_gf_channel_label` filter result.

## Requirements

### Functional Requirements

- **FR-001**: Two derived keys, `channel` and `source_summary`, are accepted by `mapped_key()` for every adapter (fields `ct_channel`, `ct_source_summary`). They are not added to `get_field_mapping()`, so Woo/EDD order meta, `Woo_Order_Privacy` and the GTM starter kit do not change.
- **FR-002**: Values are computed on the server at submit time from the cookie payload only, inside or right after `resolve_submitted_attribution()`. Posted values for these two keys are always ignored.
- **FR-003**: When `refresh_allowed()` is false or the payload is empty, both keys are `''`.
- **FR-004**: `ct_channel` is the last-touch label: `lt_channel` from the cookie, else `Gf_Channel_Resolver::resolve()` on the payload with `lt_referrer` and the current host, else `Unknown`. [NEEDS CLARIFICATION: last touch or first touch? Gravity Forms already stores both. Recommended default: last touch, the visit that produced the lead.]
- **FR-005**: `ct_source_summary` format, exact: `<channel> / <campaign> / <path>`, separator space-slash-space, always three slots. `<channel>` is the FR-004 value. `<campaign>` is `lt_campaign`, or `(not set)`. `<path>` is the path of `lt_landing_page` without scheme, host, query or fragment, or `(not set)`. Examples: `Google Ads / spring-sale / /landing`; `ChatGPT Ads / (not set) / /pricing`; `Unknown / (not set) / /`.
- **FR-006**: Labels are the existing resolver labels only. [NEEDS CLARIFICATION: the issue lists `Direct` and `Referral`, which neither resolver returns. Recommended default: no new labels here; a label change goes to both resolvers in its own issue with the parity fixture.]
- **FR-007**: Rendered HTML for both fields is always empty, regardless of the render filter.
- **FR-008**: The resolver call reuses `Gf_Channel_Resolver`; this change does not edit its rules. It merges after #266.
- **FR-009**: Docs: `docs/reference/INTEGRATIONS.md` (field list, each form guide names `ct_source_summary` as the email field), `docs/tutorials/01-lead-form-attribution.md`, readmes if the claim is user-facing.

### Key Entities

- **Source summary**: one string, three slots, at most 255 bytes, computed per submit, never stored in the cookie.

## Success Criteria

- **SC-001**: PHPUnit for FR-005 covers the examples above, a missing campaign, a missing landing page, a 300-byte campaign and consent denial.
- **SC-002**: One PHPUnit test per adapter (ten today, plus #258 adapters if merged first) shows both fields filled by key at submit.
- **SC-003**: The JS/PHP parity test passes on the shared fixture with zero mismatches.
- **SC-004**: Source-present / runtime-unverified until one E2E run shows the summary in a stored entry and an email.

## Assumptions

- Adapters whose pattern is `automatic_hidden` or `hook_storage` (CF7, Fluent, Elementor, Ninja; `includes/Intelligence/class-form-readiness-analyzer.php:33-44`) expose the two keys the same way they expose other keys; whether each one adds them automatically or needs a site-added field is checked per adapter during planning (unverified).
- Gravity Forms merge tags (`class-gf-merge-tags.php`) are out of scope.
