# Feature Specification: HubSpot form leads with opt-in `user_data` for Google Ads Enhanced Conversions

**Feature Branch**: `feat/hubspot-enhanced-conversions`

**Created**: 2026-12-09

**Status**: Draft, not started. US1 is gated on a live HubSpot test (see "Gate" below). Every claim about current ClickTrail behaviour is source-read from `main`, nothing was run.

**Input**: GitHub issue [#127](https://github.com/vizuh/click-trail-handler/issues/127). The issue names the spec path `specs/004-hubspot-enhanced-conversions/`; that number is taken by `specs/004-submit-time-refresh-parity/`, and this spec replaces that reference. Builds on [spec 003](../003-hubspot-form-capture/spec.md) (HubSpot embedded form capture).

## Context

- The HubSpot `lead` is pushed from `trackHubSpotFormEvent()` and `pushHubSpotLead()` (`assets/js/clicutcl-events.js:2353-2379`, `:2405-2418`) and reads only form ID, instance ID and conversion ID. Spec 003 FR-006 forbids `getFieldValue()` / `getFormFieldValues()`, and `docs/guides/SECURITY-PRIVACY.md:193-198` documents that no submitted field value reaches `dataLayer` or the events route.
- `pushEvent()` (`assets/js/clicutcl-events.js:91-122`) pushes the whole event object to `dataLayer` (`:120`), prints it to the console when debug is on (`:118`) and sends a separately built canonical event to the server (`:121`, `:147-171`). The canonical event is assembled field by field (`:208-239`) and carries no `user_data`; the delivery context treats `user_data` as reserved and skips it (`:324-335`).
- The only browser `user_data` today is WooCommerce: `buildWooUserData()` (`assets/js/clicutcl-events.js:2080-2115`) holds click IDs and browser IDs, and the server-rendered thank-you push adds `hashed_email` / `hashed_phone` (`includes/integrations/class-woocommerce.php:940-971`), both behind `woo_include_user_data` and marketing consent (`:924-931`). No raw email or phone is ever pushed by `clicutcl-events.js`. This feature is the first raw PII in the browser event path.

## Gate (must pass before US1 starts)

HubSpot documents that "some form data fields can only be retrieved or set before the form is submitted" and offers no pre-submit global event for single-step forms (issue #127). On a disposable site with a real updated-editor (v4) form, record in `research.md`:

1. whether `HubSpotFormsV4.getFormFromEvent(event).getFieldValue('0-1/email')` and `getFormFieldValues()` return the submitted values inside an `hs-form-event:on-submission:success` listener;
2. the same for the phone field;
3. whether `getConversionId()` is set at that moment (spec 003 T001, still open in `specs/003-hubspot-form-capture/tasks.md:7`).

If (1) is false, US1 is not built as written: the spec goes back to draft with a different capture point or is closed as not feasible from the browser. US2 and US3 do not depend on the gate.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - A HubSpot lead carries normalised `user_data` (Priority: P1, gated)

A site owner turns on the new setting. A visitor with marketing consent submits a HubSpot form. The `lead` in `dataLayer` carries `user_data` so a Google Ads conversion tag can send Enhanced Conversions, with `transaction_id` set to the conversion ID for dedupe.

**Independent Test**: Node VM test in the style of `tools/qa/hubspot-form-capture.test.js`, real `clicutcl-events.js`, stub consent bridge and a stub `HubSpotFormsV4` whose form returns field values.

**Acceptance Scenarios**:

1. **Given** the setting is on, marketing consent is granted and the form returns `email` ` Ann@Example.COM ` and phone `(415) 555-0100` with default country US, **When** `on-submission:success` fires, **Then** one `lead` is pushed with `user_data = { email: 'ann@example.com', phone_number: '+14155550100' }` and `transaction_id = <conversionId>`.
2. **Given** the optional pre-hash mode is on, **Then** `user_data` carries the SHA-256 hex of the normalised values under Google's hashed field names and no plain value.
3. **Given** the setting is off (the default), **Then** the `lead` is identical to today's and no field value is read.
4. **Given** marketing consent is denied, pending or withdrawn, or analytics-only, **Then** no field value is read and no `user_data` is attached (the `lead` itself follows spec 003).
5. **Given** a legacy `hsFormCallback` message, **Then** no `user_data` is attached and `data` is still never read.

### User Story 2 - PII stays in the browser `dataLayer` push only (Priority: P1)

**Independent Test**: same harness; capture the `fetch` body and every storage write.

**Acceptance Scenarios**:

1. **Given** US1 scenario 1, **Then** the body sent to `/clicutcl/v2/events/batch` contains no email, phone or hash of either, in `marketing_trail`, `lead_context`, `delivery_context`, `identity` or anywhere else.
2. **Given** US1 scenario 1, **Then** no cookie, `localStorage` or `sessionStorage` key is written with a field value, and dedupe markers hold no field value.
3. **Given** debug logging is on, **Then** the console output shows `user_data` redacted.

### User Story 3 - GTM guidance (Priority: P2)

**Acceptance Scenarios**:

1. **Given** `docs/tutorials/04-gtm-starter-kit.md`, **Then** it describes a Google Ads conversion tag on the `lead` event with a "Code" user-provided-data variable reading the `user_data` data-layer key, a dedicated conversion action, and the warning not to run it alongside HubSpot's native Google Ads conversion sync on the same action unless dedupe is confirmed.

### Edge Cases

- Email field missing or empty: no `email` key; both missing: no `user_data` object, `lead` still pushed.
- Phone that cannot be resolved to `^\+[1-9][0-9]{6,14}$` is dropped, never sent as typed (same rule as `Identity_Resolver`, `docs/guides/SECURITY-PRIVACY.md:179-189`).
- `getFieldValue()` throws, returns an array or a non-string: treated as empty.
- No conversion ID: `transaction_id` is omitted (the nonce fallback `event_id` is not a stable cross-system ID).
- Pre-hash uses `crypto.subtle.digest`, which is asynchronous and needs a secure context; the `lead` push must not be lost or duplicated while hashing. Without `crypto.subtle`, pre-hash mode sends no `user_data`.
- Any tag in the site's GTM container can read the raw values while they are in `dataLayer`; the setting help says so.

## Requirements *(mandatory)*

### Functional Requirements

- **FR-001**: A new setting (proposed name `hubspot_enhanced_conversions`, beside `woo_include_user_data` in `includes/Modules/GTM/class-gtm-settings.php:65`, `:122`, `:209`) MUST default to off and be localised to the events script.
- **FR-002**: Field values MUST be read only when the setting is on, `ClickTrailConsent.isGranted()` is true and live marketing consent is granted (as `buildWooUserData()` checks, `assets/js/clicutcl-events.js:2089-2092`), and only inside the v4 success handler. Spec 003 FR-006 is amended to allow exactly this.
- **FR-003**: Only email and phone are read, by the internal names `0-1/email` and `0-1/phone` (to be confirmed by the gate). Address is out of scope for v1.
- **FR-004**: Normalisation: email trimmed and lower-cased; phone to E.164 with the default country localised from PHP through the existing `clicutcl_identity_default_country` filter; invalid phone dropped.
- **FR-005**: `user_data` and `transaction_id` MUST appear only in the `dataLayer` push. `buildCanonicalEvent()`, `buildMarketingTrailEnvelope()`, `extractLeadContext()` and `extractDeliveryContext()` MUST NOT copy them, and a test MUST assert the server body has none.
- **FR-006**: No browser storage write and no server storage of the values. The REST route and server logs are unchanged because the values never arrive.
- **FR-007**: `debugLog` MUST redact `user_data` values.
- **FR-008**: Optional pre-hash sub-setting (off by default) sends SHA-256 hex of normalised values under Google's hashed keys. [NEEDS CLARIFICATION: ship pre-hash in v1 or plain only? Recommended default: plain only in v1, since Google's tag hashes before sending and plain keeps the push synchronous.]
- **FR-009**: Docs MUST be updated: `docs/guides/SECURITY-PRIVACY.md` (PII boundary, the HubSpot paragraph at `:193-198`), `docs/reference/INTEGRATIONS.md`, `docs/reference/integration-capabilities.json`, `docs/guides/SETTINGS-AND-ADMIN.md`, `docs/tutorials/04-gtm-starter-kit.md`, readmes. The change goes through `/code-review` as a security and privacy change.

### Key Entities

- **HubSpot `user_data`**: `{ email?, phone_number? }` (or the hashed equivalents), browser `dataLayer` only.

## Success Criteria *(mandatory)*

- **SC-001**: The gate result is recorded with the HubSpot embed version and date before any US1 code.
- **SC-002**: VM tests: 0 field reads with the setting off or without marketing consent; 0 field values in the server body, storage or debug log.
- **SC-003**: A live submission on a disposable site shows one `lead` with the expected `user_data` and `transaction_id`. Until then the feature is source-present / runtime-unverified.

## Assumptions

- Google's EC for web accepts unhashed values from a "Code" variable and hashes them itself (Google docs 9888145 and 13262500, as quoted in the issue, verified there on 2026-10-22, not rechecked here). Hashed field names follow the same docs and are confirmed at plan time.
- The site owner's privacy policy and Google Ads customer-data terms cover Enhanced Conversions (issue #127 "Blocked on"); ClickTrail cannot check this and the setting help states it.
