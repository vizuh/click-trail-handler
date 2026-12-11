# Feature Specification: OpenAI Conversions API adapter with stored `oppref`

**Feature Branch**: `Atroci/ct-openai-capi`

**Created**: 2026-12-09

**Status**: Draft, not started

**Input**: GitHub issue [#255](https://github.com/vizuh/click-trail-handler/issues/255). Capture and labelling of `oppref` shipped in 1.14.0 ([../016-paid-markers-gad-oppref/spec.md](../016-paid-markers-gad-oppref/spec.md)). `obref` capture is #209.

## Context (current behaviour, source-read)

- `oppref` is a paid marker, stored top level plus `ft_`/`lt_` (`includes/Core/class-attribution-provider.php:88-92`, `:361-369`), and never a click ID. Woo and EDD order meta store it as `_clicutcl_oppref` (`docs/reference/INTEGRATIONS.md:411`).
- Every server-side adapter is a scaffold: it POSTs ClickTrail's own JSON with `collector=<key>` to the one configured `endpoint_url` (`includes/server-side/class-linkedin-capi-adapter.php:58-84`) and builds no provider auth (`docs/reference/integration-capabilities.json:350-357`). `Dispatcher::build_adapter()` passes only endpoint and timeout (`includes/server-side/class-dispatcher.php:492-518`). The issue's "handled like the other adapters' secrets" therefore has no precedent in `includes/server-side/`; the only write-only, optionally encrypted secrets live in `includes/tracking/class-settings.php` (`:27-56`, `sanitize_secret_update()` `:486`).
- Adapters are listed in `config/feature-registry.json` (`delivery_adapters`, e.g. `:70-80`), allowlisted in `Dispatcher::ALLOWED_ADAPTERS` (`class-dispatcher.php:60-68`) and labelled in `Admin::translate_adapter_label()` (`includes/admin/class-admin.php:516-534`).
- `Dispatcher::dispatch()` applies consent, `Dedup_Store`, the circuit breaker and the retry queue to every adapter (`class-dispatcher.php:157-251`). Retries re-check consent from `clicutcl_queue_consent_snapshot`, never the worker cookie (`includes/server-side/class-queue.php:283-306`, `:441-466`).
- WooCommerce purchase uses `event_id = purchase_<order_id>` (`includes/integrations/class-woocommerce.php:517`) and pushes the same ID to `dataLayer` (`:894-896`), so a GTM-loaded pixel can reuse it.
- ClickTrail event names: `purchase` (Woo, EDD `includes/integrations/class-edd.php:364`), `form_submission` (`includes/server-side/class-event.php:385`), `lead` (Typeform webhook), `sign_up` (Ultimate Member `includes/integrations/class-ultimate-member.php:237`). Event `timestamp` is Unix seconds (`class-event.php:107`).

## OpenAI facts used (read 2026-12-09 from the two pages linked in the issue)

- Endpoint `POST https://bzr.openai.com/v1/events?pid=<PIXEL_ID>`, header `Authorization: Bearer <Conversions API key>` (not the Advertiser API key).
- Body: top-level `events` array; each event in the example has `id`, `type`, `timestamp_ms`, `action_source` (`web` is the only value shown), `source_url`, and `data` with `type`, `amount` (minor units, 8900 = USD 89.00) and `currency`.
- Event types named: `order_created`, `lead_created`, `custom`. Dedup: pixel `event_id` equals API `id`, same event name; reuse the ID on retries.
- `oppref` is not captured by the API; include the original value. `"validate_only": true` at the top level validates without recording.
- Not stated on those pages, so unverified: where `oppref` sits in the event JSON, the registration event name, which fields are required, response codes, rate limits, user-data field names.

## User Scenarios & Testing

### User Story 1 - WooCommerce order reaches OpenAI with its `oppref` (Priority: P1)

A store runs ChatGPT Ads. A visitor lands with `?oppref=abc123` and buys. The site owner wants the order counted in OpenAI Ads without a browser pixel firing.

**Independent Test**: PHPUnit payload fixture with a mocked `wp_remote_post`.

**Acceptance Scenarios**:

1. **Given** adapter `openai_capi` with pixel ID and key set, and a Woo order whose attribution holds `oppref=abc123`, **When** the purchase dispatches, **Then** one POST goes to the endpoint above with the bearer key, one event of type `order_created`, `id` `purchase_<order_id>`, `timestamp_ms` = event timestamp x 1000, `action_source` `web`, `data.amount` in minor units, `data.currency`, and `oppref` exactly `abc123`.
2. **Given** the order has no `oppref`, **Then** the event is sent without an `oppref` key (no empty string).
3. **Given** `oppref` contains characters such as `-`, `_` or `.`, **Then** it is sent byte-for-byte as stored: not hashed, trimmed, lowercased or URL-encoded again.

### User Story 2 - Consent, dedup and retry behave like other adapters (Priority: P1)

**Acceptance Scenarios**:

1. **Given** consent is required and marketing is denied for the order, **Then** nothing is sent and the result is `consent_denied`.
2. **Given** OpenAI answers 5xx, 408 or 429, **Then** the event is queued with the same `id`; on retry the queue re-checks consent and resends the same `id`.
3. **Given** OpenAI answers another 4xx, **Then** the event is not queued and `adapter_rejected` is counted.
4. **Given** the same `purchase_<order_id>` dispatches twice, **Then** `Dedup_Store` skips the second.
5. **Given** the GTM pixel fires `order_created` with `event_id: purchase_<order_id>`, **Then** the server event uses the same string as `id` (dedup is OpenAI's job; runtime-unverified).

### User Story 3 - Leads and registrations (Priority: P2)

**Acceptance Scenarios**:

1. **Given** a `form_submission` or `lead` event, **Then** it is sent as `lead_created` with the form `event_id` as `id` and no `data.amount`.
2. **Given** a `sign_up` event, **Then** it is sent as the registration type [NEEDS CLARIFICATION: verify against OpenAI docs; the pages read list only `order_created`, `lead_created`, `custom`. Recommended default: send as `custom` with `custom_event_name` `registration_completed` until the Supported Events page is checked].
3. **Given** any other event name (`wa_click`, `order_refund`, `order_paid`, page events), **Then** it is skipped with reason `unsupported_event`, not sent and not queued.

### User Story 4 - Owner can test the connection (Priority: P2)

**Acceptance Scenarios**:

1. **Given** the adapter is configured, **When** the owner clicks Endpoint Test in Diagnostics (`includes/admin/traits/trait-admin-diagnostics-ajax.php:84`), **Then** `health_check()` sends one request with `"validate_only": true` and a synthetic event, and reports the HTTP status; nothing is recorded in OpenAI.
2. **Given** the key is missing, **Then** the test reports "not configured" and makes no request.

### Edge Cases

- Zero-decimal currencies (JPY): amount uses the currency's minor-unit exponent, not a fixed x100. Unverified against OpenAI.
- `oppref` longer than 128 characters cannot be stored (spec 016 FR-001), so it is never sent truncated.
- Only `ft_oppref` present (last touch was a different channel): not sent; last touch only (see Assumptions).
- Queue rows store `endpoint`; the key is never written to the queue payload, logs or Diagnostics output.
- A refund or cancellation is not sent; OpenAI retraction is out of scope.

## Requirements

### Functional Requirements

- **FR-001**: New adapter key `openai_capi`, class `CLICUTCL\Server_Side\OpenAI_Capi_Adapter` implementing `Adapter_Interface`, registered in `config/feature-registry.json`, `Dispatcher::ALLOWED_ADAPTERS` and `translate_adapter_label()`.
- **FR-002**: Settings: Pixel ID (plain text) and Conversions API key (write-only, masked to admin clients, covered by `encrypt_secrets_at_rest`, using the existing secret helpers). The owner never types the endpoint URL; the dispatcher's `missing_endpoint` gate must not block this adapter.
- **FR-003**: Event mapping: `purchase` to `order_created`; `form_submission` and `lead` to `lead_created`; `sign_up` per US3.2; everything else skipped.
- **FR-004**: `id` is the ClickTrail `event_id` unchanged, on first send and every retry.
- **FR-005**: `oppref` is read from the event attribution (top-level `oppref`, else `lt_oppref`), sent unchanged, and omitted when empty. Its JSON location [NEEDS CLARIFICATION: verify against OpenAI docs; the pages read do not show it in the event JSON. Recommended default: block implementation until the Conversions API reference is read and cited].
- **FR-006**: No new consent, dedup, breaker or queue path: delivery goes through `Dispatcher::dispatch()` and `Queue::process_row()` unchanged.
- **FR-007**: No user data is sent in this version. Hashed matching is a follow-up that must reuse the existing identity hashing path.
- **FR-008**: Docs: `docs/reference/INTEGRATIONS.md`, `docs/reference/integration-capabilities.json`, `docs/guides/SETTINGS-AND-ADMIN.md`, readme integration list; all labelled source-present / runtime-unverified.

### Key Entities

- **OpenAI event**: `id`, `type`, `timestamp_ms`, `action_source`, `source_url`, `data`, `oppref`.
- **Adapter settings**: `openai_pixel_id`, `openai_capi_key` (secret).

## Success Criteria

- **SC-001**: PHPUnit covers US1 to US4, including the exact request body and headers, retry with the same `id`, and consent denial at dispatch and at retry.
- **SC-002**: A grep of the queue table, debug log and Diagnostics JSON after a failed send finds no API key.
- **SC-003**: The status stays source-present / runtime-unverified until one order is seen in a live OpenAI Ads account.

## Assumptions

- Last touch decides: ChatGPT Ads credit goes to the click that brought the buyer back. A first-touch-only `oppref` is not sent.
- `source_url` is the event page URL already redacted by `Attribution_Provider::redact_sensitive_query()` (`class-event.php:121-125`).
- The OpenAI pixel stays in GTM; ClickTrail does not load it.
- Event `timestamp` for a Woo purchase is the dispatch time, not the order creation time (not verified; seconds precision only).
