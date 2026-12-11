# Feature Specification: UTM link builder with a channel check

**Feature Branch**: `026-utm-link-builder`

**Created**: 2026-12-09

**Status**: Implemented in the PR for branch `ccr-91ff6eaf-3k60n9-utm-link-builder` (Settings Capture tab card, defaults for both clarifications). FR-003/FR-004 (shared PHP medium constant and paid-medium step) are left to draft PR #266; until it lands the builder reports `Unknown` plus the paid-medium note for links such as `google`/`cpc`, and the fixture holds only cases both classifiers agree on, so SC-002's paid-medium cases are not yet covered. Unverified: the card in a real browser and WordPress.

**Status update (2026-12-11)**: #266 has landed, so `google`/`cpc` now reports Google Ads (re-run through `Utm_Link_Builder` on a local WordPress 7.2 site). The builder moved off the Capture tab to its own screen, ClickTrail > Link Builder (`page=clicutcl-link-builder`), in the 2.0.0 admin reorganization; logic and AJAX action are unchanged. Checked in Chromium on that local site: Enter builds the link, and `newsletter`/`email` shows `Unknown` with its warning.

**Input**: GitHub issue [#261](https://github.com/vizuh/click-trail-handler/issues/261). A mislabelled campaign link produces an Unknown or wrong channel that no classifier fix can repair after the click. ClickTrail has no link tool today.

## Current behaviour (read from source)

- The browser classifier is `resolveChannelLabel()` (`assets/js/clicutcl-attribution.js:553-623`). `utm_medium` matters in two places only: `fbclid` plus a medium in `PAID_MEDIUMS` gives `Facebook Ads` (`:568`), and a medium in `PAID_MEDIUMS` with no click ID gives an ad label from `utm_source` through `paidLabelFromSource()` (`:579`, `:499-510`). `PAID_MEDIUMS` is `cpc, ppc, paid, paidsearch, paid_social` (`:494`). Any other medium (`email`, `social`, `newsletter`) never decides the channel; source, AI-source and referrer rules do.
- `resolveChannelLabel()` is private to the script's closure; `window.ClickTrail` (`:1501`) does not expose it, so admin JS cannot call it today.
- The server mirror is `Gf_Channel_Resolver::resolve()` (`includes/integrations/forms/class-gf-channel-resolver.php:140`). Its `fbclid` check uses an inline list `cpc, paid_social, paid` (`:179`), three of the five JS values, and it has no paid-medium step at all. Run locally with a stubbed `sanitize_text_field`, it returns `Unknown` for `utm_source=google&utm_medium=cpc` (the JS rule at `:579` gives `Google Ads`) and `Facebook Organic` for `fbclid` with `utm_medium=ppc`.
- PHP/JS parity is tested from one shared fixture, `tests/fixtures/ai-channel/cases.json`, read by `tools/qa/ai-channel.test.js:14` (real script in a Node VM) and `tests/unit/AiChannelParityTest.php:28` (calls `resolve()` with the params as payload). No case in it sets `utm_medium`.
- Admin: the Settings app has four tabs, `capture`, `forms`, `events`, `delivery` (`includes/admin/class-admin.php:366-395`, `assets/js/admin-settings-app.js:307`). Diagnostics is a separate submenu, `page=clicutcl-diagnostics` (`includes/admin/class-admin.php:190-197`). Diagnostics already builds a copy-only test URL from observed UTM values (`Attribution_Readiness_Analyzer::build_test_url()`, `includes/Intelligence/class-attribution-readiness-analyzer.php:284`, returned by `ajax_attribution_readiness()` in `includes/admin/traits/trait-admin-diagnostics-ajax.php:587-651`).

## User Scenarios & Testing

### User Story 1 - Build a tagged link (Priority: P1)

An operator enters a landing URL, source, medium, campaign and optional term and content, and copies a tagged URL.

**Independent Test**: PHPUnit on the builder function; no browser needed.

**Acceptance Scenarios**:

1. **Given** `https://example.com/offer`, source `Google`, medium `CPC`, campaign `Spring Sale`, **When** the operator builds the link, **Then** the result is `https://example.com/offer?utm_source=google&utm_medium=cpc&utm_campaign=spring%20sale` (lower-cased, RFC 3986 encoded).
2. **Given** a landing URL that already has a query string such as `?ref=nav`, **Then** the existing parameters are kept and the UTM parameters are added after them; an existing `utm_*` parameter is replaced, not duplicated.
3. **Given** a URL with a fragment, **Then** the UTM parameters go before the `#`.
4. **Given** an empty source or medium, **Then** no link is offered and the empty field is named.

### User Story 2 - Warn when the link will not get the expected channel (Priority: P1)

**Acceptance Scenarios**:

1. **Given** source `google` and medium `cpc`, **Then** the screen shows the channel the classifier gives (`Google Ads`) and no warning.
2. **Given** source `newsletter` and medium `email`, **Then** the screen warns that a click arriving without a referrer will be stored as `Unknown`, and shows the result.
3. **Given** medium `paid-social` or `cpm` (not in `PAID_MEDIUMS`), **Then** the warning says the medium is not treated as paid and names the channel the classifier gives instead.
4. **Given** the same inputs, **Then** the label shown equals what `resolveChannelLabel()` stores for a landing with those parameters and no referrer, and what `Gf_Channel_Resolver::resolve()` returns for the same payload.

### User Story 3 - Nothing is kept (Priority: P2)

**Acceptance Scenarios**:

1. **Given** the operator builds ten links, **Then** no option, post, transient, table row or log entry is written, and nothing is sent off the site.
2. **Given** a reload of the screen, **Then** the fields are empty (a per-browser draft in `localStorage` is acceptable but not required).

### Edge Cases

- A value containing a ValueTrack or Meta macro (`{campaignid}`, `{{ad.name}}`): build the link unchanged and say the platform must substitute it; ClickTrail drops unsubstituted `{{...}}` values on capture (`includes/Core/class-attribution-provider.php:318`).
- A landing URL on another host: allowed (cross-domain campaigns), with a note that ClickTrail must run on that host.
- Non-HTTP schemes, credentials in the URL, control characters: rejected.
- A source that is an AI assistant (`chatgpt.com`): the classifier returns the AI label from `utm_source` alone; no warning.
- The warning describes the no-referrer case. With a referrer (for example a social link clicked on `facebook.com`) the real channel can differ; the screen says so once, in plain text.

## Requirements

### Functional Requirements

- **FR-001**: The builder lives in the Settings app `capture` tab as a card, or as a Diagnostics section next to Attribution Readiness. [NEEDS CLARIFICATION: Settings `capture` tab or Diagnostics? Recommended default: a `capture` tab card, because it is a setup task and Diagnostics is for checking a live site.]
- **FR-002**: Values are trimmed and lower-cased. Spaces are encoded as `%20`. Each value is at most 255 bytes, the same cap as `Attribution_Provider::sanitize()` (`includes/Core/class-attribution-provider.php:321`).
- **FR-003**: The channel check calls the existing classifier; it does not hold its own medium list. There must be exactly one medium list per language: `PAID_MEDIUMS` in the JS file and one new PHP constant in `Gf_Channel_Resolver` that both the `fbclid` rule (`:179`) and a new paid-medium step use. No third copy in the builder.
- **FR-004**: Before the builder ships, `Gf_Channel_Resolver::resolve()` gains the paid-medium step the JS has at `:579` (with `paidLabelFromSource()`), and its `fbclid` medium list is replaced by the shared constant, so the two classifiers agree on medium handling.
- **FR-005**: The check runs server-side through `Gf_Channel_Resolver::resolve( $params, '', $site_host )` behind an admin AJAX action with a nonce and `manage_options`, because the JS classifier is not exported. [NEEDS CLARIFICATION: warn only when the result is `Unknown`, or also when a medium looks paid but is not in the list? Recommended default: warn when the result is `Unknown`, and add a second, softer note when the medium contains `paid`, `cpc`, `ppc` or `cpm` but the result is not an Ads label.]
- **FR-006**: The AJAX action writes nothing and logs nothing. No short links, no QR codes, no click counting, no stored link history.
- **FR-007**: The output is a copy-only text field; copying needs an explicit click, as with the Diagnostics test URL.
- **FR-008**: Docs: `docs/guides/SETTINGS-AND-ADMIN.md` (new card or section) and `docs/reference/INTEGRATIONS.md` (AI assistant channel labels section, medium rule).

### Key Entities

- **Link request**: landing URL plus `utm_source`, `utm_medium`, `utm_campaign`, optional `utm_term`, `utm_content`. Not persisted.
- **Channel result**: one label string from the classifier, plus an optional warning code.

## Success Criteria

- **SC-001**: A new fixture (either new cases with `utm_medium` in `tests/fixtures/ai-channel/cases.json` or a sibling `tests/fixtures/channel-medium/cases.json`) passes in both `tools/qa/ai-channel.test.js` and the PHPUnit parity test, and the builder's own tests read the same file.
- **SC-002**: The fixture covers at least: each of the five paid mediums with a known source, a paid medium with an unknown source (`Paid Search` / `Paid Social`), `fbclid` plus `ppc`, `email`, `social`, an AI source, an empty medium.
- **SC-003**: `grep` finds the paid medium values in exactly two source files (one JS, one PHP).
- **SC-004**: A builder session leaves the database unchanged (row counts and `wp_options` checked in the unit test).

## Assumptions

- The PHP classifier fix (FR-004) changes stored `ct_ft_channel` for future Gravity Forms entries that fall back to the server resolver; old entries are not rewritten.
- The JS file stays the reference mirror of the Apointoo classifier (`assets/js/clicutcl-attribution.js:490-494`); the PHP constant mirrors the JS list.
- Runtime verification in a real browser and WordPress is a follow-up; unit and Node VM tests are the bar for this spec.
