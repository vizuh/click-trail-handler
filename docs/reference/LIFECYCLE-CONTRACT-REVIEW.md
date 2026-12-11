# Audit: spec 011 (Offline Conversion Handoff) and `POST /clicutcl/v2/lifecycle/update`

> **Provenance:** read-only audit generated 2026-12-11 against `main` @ `95172ec` (before the schema v6 / Conversions
> branch). Line numbers refer to that commit. Findings marked Unverified were not run. Treat this as an input to planning,
> not as release evidence.
> **Spot-checked 2026-12-11:** findings 2 (the admin "Enable lifecycle endpoint" setting is not read by
> `lifecycle_permissions_check()`), 3 (no rate limit on this route) and 7 (the generated `event_id` hashes the whole body,
> including a body `token`) were confirmed by reading the code. They are pre-existing and are **not** fixed on this branch.
> **Fixed since (vizuh/click-trail-handler#291):** findings 2, 3 and 7. Token callers are refused with 403
> `lifecycle_disabled` while the setting is off, are rate limited per IP under scope `lifecycle`, and a derived `event_id`
> hashes only the sanitized `stage`, `lead_id` and `provider`. Tests: `tests/unit/LifecycleEndpointHardeningTest.php`.
> The rest of this audit is unchanged and still describes `95172ec`.
> **Schema number conflict:** spec 011 FR-008 asks for `DB_VERSION` 6. The Conversions branch already uses 6 for the
> touch-events columns, so spec 011 must target 7 (or later) when it is implemented.


Scope: read-only review of `specs/011-offline-conversion-handoff/` and the current lifecycle route, at HEAD `95172ec`. Nothing was run: no PHPUnit, no E2E, no network calls. "Tested" below means an assertion exists in a named test file. I did not see those tests pass in this audit.

Evidence labels:
- **Tested**: implemented and tested (test file named).
- **Unverified**: implemented but runtime-unverified (source only, no test).
- **Doc-only**: documented but not implemented.
- **Missing**: missing.
- **Unknown**: could not be settled from the source.

## 1. Headline findings (most severe first)

1. **Spec 011 is not implemented at all.**
   - The spec says it is "Draft, not started" (`specs/011-offline-conversion-handoff/spec.md:7`) and every task is unchecked (`tasks.md:3`, `tasks.md:21-26`).
   - None of its artifacts exist:
     - no `includes/offline/` directory
     - no `Conversion_Store` or `clicutcl_conversions` anywhere in `includes/` or `tests/`
     - `DB_VERSION` is still 5 (`includes/database/class-installer.php:23`); FR-008 asks for 6
     - no `tests/unit/OfflineStageTest.php`
   - So for this route, everything in US4, FR-007, FR-008 and FR-012 is **Missing**: `value`, `currency`, `occurred_at`, `order_id`, `provider_ref`, `recorded`, the stage row, and `reason: lead_not_found`.
2. **FR-012 / R14 was decided but is not enforced.**
   - The decision is in `research.md:91-93`.
   - `lifecycle_permissions_check()` never reads `lifecycle.crm_ingestion.enabled` (`includes/api/class-tracking-controller.php:911-943`).
   - The admin UI presents that setting as "Enable lifecycle endpoint ... Turn on the REST endpoint used by your CRM or backend" (`assets/js/admin-settings-app.js:1296`). It defaults to 0 (`includes/tracking/class-settings.php:110-115`).
   - The UI only disables the token input while the endpoint is off (`assets/js/admin-settings-app.js:1299-1300`). It does not clear the stored token.
   - Concrete scenario: enable the endpoint, save a token, then switch the endpoint off. The route still accepts that token, because only the `lifecycle_ingestion` flag (default 1, `class-settings.php:72`) and the token are checked (`class-tracking-controller.php:926-939`).
   - A token supplied through the `clicutcl_lifecycle_token` filter (`class-settings.php:347`) also opens the route regardless of the UI setting.
3. **There is no rate limit on token callers.**
   - FR-007 and `research.md:79` require `check_rate_limit( 'lifecycle' )`.
   - The route has no `check_rate_limit` call. The calls in the controller are at `class-tracking-controller.php:263, 458, 496, 590, 658`, none in `lifecycle_permissions_check()` or `lifecycle_update()`. Status: **Missing**.
   - `docs/reference/REST-API.md:286` ("request passes auth and rate-limit checks") and `:298` imply that every route is rate limited. That is inaccurate for this route.
4. **A 500 tells the CRM to retry even when retrying cannot help or will duplicate.**
   - Two cases end in `500 dispatch_failed` (`class-tracking-controller.php:982-986`), which `REST-API.md:190` documents as "so the provider retries":
     - A collector `2xx` with an error body: `Adapter_Result::from_http()` marks it failed and non-retryable (`includes/server-side/class-adapter-result.php:131-147`). The code comment there says a re-send "would duplicate the event at the destination".
     - A terminal `4xx`: it is non-retryable and not queued (`includes/server-side/class-dispatcher.php:241-245`).
   - No dedup mark is written on failure (`class-dispatcher.php:248-250`), so a CRM retry with the same `event_id` re-sends to the collector.
   - Status: **Unverified** (no test covers the 2xx-error-body or 4xx path for this route).
5. **A caller can assert consent through a Cookie header.**
   - `lifecycle_update()` passes no `consent`, so the translator falls back to `Consent::get_state()`, which reads `$_COOKIE` (`includes/tracking/class-event-translator-v1-to-v2.php:59-64`, `includes/server-side/class-consent.php:26-72`).
   - The dispatcher treats any live consent cookie as authoritative (`class-dispatcher.php:563-567`).
   - So a token holder can send `Cookie: ct_consent=granted` and pass strict consent. A `consent` field in the JSON body is ignored, which is documented (`REST-API.md:256-257`).
   - The docs describe only the administrator-browser case (`REST-API.md:250-251`, `docs/guides/SECURITY-PRIVACY.md:380-381`).
   - Status: **Unverified**; no lifecycle consent test exists.
6. **"Queued" may never be delivered under consent-required modes.**
   - Retry requires a `clicutcl_queue_consent_snapshot` resolver whenever consent mode is on and not `relaxed` (`includes/server-side/class-consent.php:118-126`, `includes/server-side/class-queue.php:283-307`).
   - With no resolver, the row stays `consent_unresolved` indefinitely (`class-queue.php:441-458`).
   - Meanwhile the CRM was told `queued: true` and "must not resend" (`REST-API.md:189`).
   - Status: **Unverified**.
7. **The auto-generated `event_id` hashes the whole body, including a body `token`.**
   - It is `'lifecycle_' . md5( $stage . '|' . $lead_id . '|' . wp_json_encode( $payload ) )` (`class-tracking-controller.php:961-963`).
   - Consequences:
     - (a) the same logical update sent with different key order, an extra field, or a rotated token gets a new id, so dedup misses;
     - (b) an md5 derived from the secret is sent to the collector, queued (`class-queue.php:221-231`) and stored in `wp_clicutcl_touch_events.event_id`.
   - Status: **Unverified**.

## 2. Area-by-area verification

| Area | Current behaviour | Evidence | Status |
|---|---|---|---|
| Route registration | Always registered; not gated by any setting at registration | `class-tracking-controller.php:178-188` | Unverified |
| Body size cap | Over 128 KB returns 413 `payload_too_large`, before auth | `class-tracking-controller.php:60`, `:912-920` | Unverified (no lifecycle 413 test) |
| Auth: admin | `current_user_can('manage_options')` returns true and **skips the `lifecycle_ingestion` flag** | `class-tracking-controller.php:922-924` | Tested for the token bypass (`tests/unit/RestAuthPermissionsTest.php:530-537`). The flag bypass is not tested. |
| Auth: flag | `lifecycle_ingestion` off returns 403 `lifecycle_disabled` | `class-tracking-controller.php:926-928` | Tested (`RestAuthPermissionsTest.php:509-528`) |
| Auth: token source | Header `x-clicutcl-crm-token`; if absent, body `token` | `class-tracking-controller.php:930-934` | Header path tested (`RestAuthPermissionsTest.php:460-492`). Body path not tested. |
| Token comparison | `hash_equals( $expected, $token )`, with `'' === $expected` rejected first. Timing-safe on content; leaks only length, which is inherent to `hash_equals` | `class-tracking-controller.php:936-939` | Tested: wrong, missing, empty-configured and correct tokens (`RestAuthPermissionsTest.php:451-507`) |
| Token normalisation asymmetry | Stored token keeps exact bytes on save (`class-settings.php:489-510`), but `get_lifecycle_token()` re-runs `sanitize_text_field` (`class-settings.php:344-349`). The body token is also sanitised (`:933`); the header token is raw (`:930`). A token containing `<...>`, `%XX` octets or inner whitespace runs can match via the body but fail via the header, and the effective secret is weaker than the stored one. | cited lines | Unverified |
| `crm_ingestion.enabled` | Stored, shown in the UI, not enforced | see finding 2 | Doc-only (spec FR-012) / Missing |
| Authorisation scope | One shared per-site secret; no per-stage or per-caller scope; no expiry or rotation metadata | `class-settings.php:110-115`, `:344-349` | Unverified |
| Input: `stage` | `sanitize_key` (so it lowercases), then checked against an allowlist: `lead`, `book_appointment`, `qualified_lead`, `client_won`. Anything else returns 400 `invalid_stage`. | `class-tracking-controller.php:93-98`, `:953-957` | Not tested at the handler level |
| Input: `lead_id` | Optional, `sanitize_text_field`, no format or length check, no lookup against stored leads (an empty `lead_id` is accepted) | `class-tracking-controller.php:959` | Unverified |
| Input: `event_id` | Optional, `sanitize_text_field`, no length cap. The queue column is `varchar(128)` (`class-installer.php:221`). Over 128 chars either the insert fails (strict SQL mode) or the value is truncated (non-strict). | `class-tracking-controller.php:960` | Unknown at runtime |
| Input: `provider` | Free text, default `crm` | `class-tracking-controller.php:971` | Unverified |
| Input: other fields | `value`, `currency`, `occurred_at`, `order_id`, click IDs and `consent` are silently ignored. A non-object JSON body becomes `[]`, which gives 400 `invalid_stage`. | `class-tracking-controller.php:951-952`, `:965-978` | Unverified |
| Event time | Always request time (`time()`). The event is also tagged `meta.migrated_from_v1 = true` because no `event_time` is passed. | `class-event-translator-v1-to-v2.php:39-48`, `:93-95` | Unverified |
| Stage transition semantics | **None.** There is no state machine and no ordering, so `client_won` before `lead` is accepted. Each call is an independent dispatched event. Nothing is stored apart from a consent-gated touch row. | `class-tracking-controller.php:950-1003`, `class-dispatcher.php:164-168` | Unverified |
| Idempotency / dedup | Per-destination transient `Dedup_Store` on (destination, stage, event_id). TTL comes from `dedup.ttl_seconds` (default 7 days), floored at 1 hour and capped at 30 days (`class-dedup-store.php:115-127`, `:176`). It is set only after a successful send. Check-then-send-then-mark is not atomic, so two concurrent identical requests can both send. A duplicate answers 200 `success:false, skipped:true, detail:"duplicate_event"`; there is no `duplicate` key, unlike the webhook route. The queue dedupes by unique (event_name, event_id). The touch table dedupes by unique (blog_id, event_key). | `class-dispatcher.php:199-201`, `:248-250`; `class-installer.php:231`, `:261` | Unverified for this route |
| Retry | Retryable failures (network, 408, 425, 429, 5xx) and circuit-open are queued. Backoff is 60 s doubling to 3600 s, at most 5 attempts, then a `failed` dead letter. A provider resend revives a dead letter. | `class-dispatcher.php:207-240`; `class-queue.php:40`, `:187-215`, `:498-511`, `:799-803` | Queued-gives-200 tested (`tests/unit/DeliveryBreakerTest.php:195-207`). Not-queued-gives-500 tested (`DeliveryBreakerTest.php:209-218`). |
| Status codes | 413, 403 `lifecycle_disabled`, 401 `crm_unauthorized`, 400 `invalid_stage`, 500 `dispatch_failed`. Everything else is 200, including the skipped results `disabled`, `non_production_environment`, `missing_endpoint`, `consent_denied` and `duplicate_event`. | `class-tracking-controller.php:912-1003`, `class-dispatcher.php:170-201` | 401, 403 and 500 tested; the rest untested |
| Error detail leakage | A 500 echoes the dispatcher message to the caller. That can be `collector_error: <collector error text, up to 150 chars>` or a `wp_remote_post` error message. | `class-tracking-controller.php:984-985`, `class-adapter-result.php:187-210`, `includes/server-side/class-generic-collector-adapter.php:74-76` | Unverified |
| Consent | Under required consent: a cookie on the request decides if present; otherwise `consent.marketing` is false (from `EventV2::sanitize_consent`), so the result is 200 `consent_denied`, nothing is queued, and no touch row is written. | `class-dispatcher.php:548-578`, `includes/tracking/class-eventv2.php:187-199`, `includes/database/class-touch-events-store.php:52-55` | Unverified for lifecycle (no lifecycle consent test). The touch-store gate is tested in `tests/unit/TouchEventsStoreTest.php`. |
| Multisite isolation | Settings and token are per-site options (`includes/Core/Storage/class-option-cache.php:76`). `manage_options` is per site. Queue, dedup transients and touch rows are per-site tables or options, and touch rows also carry `blog_id` (`class-queue.php:697-700`, `class-dispatcher.php:167`). The delivery endpoint can be **network-shared** (`includes/server-side/class-settings.php:45-55`), so several sites' lifecycle events can reach one collector, and the auto `event_id` does not include `blog_id`. `Option_Cache`'s static request cache is keyed by option name, not blog (`class-option-cache.php:29`, `:65-67`); this route does not `switch_to_blog`, so the risk here is unknown and likely nil. | cited lines | Unverified; no multisite test |
| Logging / redaction | The token is never logged or persisted directly. The dispatch buffer (debug window only) stores event_name, event_id, adapter, status, HTTP status, message (up to 200 chars) and endpoint host (`class-dispatcher.php:761-809`). The queue payload strips `ip_address` and `user_agent` (`class-queue.php:246-253`) but keeps `lead_id` and `provider`. A 401 is not counted in failure telemetry. The md5 issue from finding 7 applies. | cited lines | Unverified |

## 3. Documentation accuracy (`docs/reference/REST-API.md`)

| Doc claim | Code | Verdict |
|---|---|---|
| "Auth model: lifecycle token" (`REST-API.md:212-214`) | Also `manage_options` (cookie with nonce, or application password), which bypasses the flag (`class-tracking-controller.php:922-924`) | Incomplete |
| Header and body token names | `x-clicutcl-crm-token` / body `token` (`:930-934`) | Not documented in REST-API.md (only in `plan.md:84`) |
| Request fields | `stage`, `lead_id`, `event_id`, `provider` | Not documented |
| Error codes 413, 403, 401, 400 | Present in code | Not documented for this route |
| Queued gives 200; 500 only when neither sent nor queued (`REST-API.md:187-191`, `:216`) | `class-tracking-controller.php:982-996` | Accurate. The "provider retries" advice is unsafe for terminal 4xx and 2xx-error-body (finding 4). |
| Consent skip gives 200 `consent_denied`; body `consent` ignored (`REST-API.md:238-280`) | Matches `class-dispatcher.php:184-186`, translator `:59-64` | Accurate. The cookie-header path is understated (finding 5). |
| Rate limiting (`REST-API.md:286`, `:298`) | None on this route | Inaccurate for lifecycle |
| `EVENT-PIPELINE.md:177` "request provides lifecycle token" | Admin path also exists | Incomplete |
| `MASTER-SPECIFICATION.md:204` "Lifecycle token (hash_equals-gated)" | True, but omits admin path and flag | Incomplete |
| "Enable lifecycle endpoint" UI text (`admin-settings-app.js:1296`) | Not enforced | Misleading |
| Spec line references `:796-880`, `:156-166` (`research.md:25`, `plan.md:46`, `tasks.md:21`) | Now `:906-1003`, `:178-188` | Stale |

## 4. Delivery-state mapping

| State | Can the code distinguish it? | How / where |
|---|---|---|
| Event collected | Partly | Only the HTTP outcome. A 2xx means auth and stage validation passed. A durable trace exists only as a `wp_clicutcl_touch_events` row, which is written only when consent allows (`class-dispatcher.php:164-168`, `class-touch-events-store.php:52-55`). There is no lifecycle or stage record (spec 011 store **Missing**). |
| Eligible | Yes, as a negative with a reason | Skips return `detail` = `disabled`, `non_production_environment`, `missing_endpoint`, `consent_denied` or `duplicate_event` (`class-dispatcher.php:170-201`). "Eligible" itself is never reported; it is implied by not being skipped. |
| Queued | Yes | Response `queued: true` (`class-tracking-controller.php:988-995`) plus a queue row (`class-queue.php:221-233`). Under consent-required modes "queued" can mean "never retried" (finding 6). |
| Delivered to configured endpoint | Yes, synchronously only | `success: true, skipped: false, detail: "sent"` means the endpoint returned 2xx with no `error` or `errors` body (`class-adapter-result.php:128-150`). A later delivery from the queue is not reported back to the caller; it is visible only as a deleted queue row plus a dedup mark (`class-queue.php:470-477`). |
| Provider accepted | No | The adapter's 2xx is from the configured endpoint (generic, sGTM, or a CAPI adapter). The code records no provider-level acceptance or match result. Generic collector and sGTM are explicitly not provider-contract verified (`docs/reference/INTEGRATIONS.md:894-896`). |
| Provider rejected | Partly | A terminal 4xx or a 2xx-with-error-body becomes `500 dispatch_failed` with message `error` or `collector_error: ...`. This is the same code as "queue insert failed" (`class-tracking-controller.php:982-986`), so callers must parse `message` to tell them apart. Dead letters are visible only in queue diagnostics. |
| Provider status unknown | Implicitly | `queued: true` with `detail` = `error` or `circuit_open`, and queue rows that are `pending` or `consent_unresolved`. There is no per-event status read-back API. `GET /diagnostics/delivery` is aggregate only (`class-tracking-controller.php:190-200`). |

## 5. Existing tests (lifecycle-specific)

- `tests/unit/RestAuthPermissionsTest.php:451-537`:
  - `test_lifecycle_rejects_missing_token`
  - `test_lifecycle_rejects_wrong_token_via_hash_equals`
  - `test_lifecycle_accepts_correct_token`
  - `test_lifecycle_rejects_when_no_token_configured`
  - `test_lifecycle_rejects_when_ingestion_disabled_even_with_correct_token`
  - `test_lifecycle_admin_bypasses_token_check`
- `tests/unit/DeliveryBreakerTest.php:195-218`:
  - `test_lifecycle_update_acknowledges_a_queued_failure_with_2xx`
  - `test_lifecycle_update_still_fails_when_the_event_was_neither_sent_nor_queued`
- No E2E or `EVIDENCE-*.md` entry mentions the lifecycle route (grep of `tools/qa/` found none).

## 6. Missing tests to make this contract-tested

Current-behaviour pins (needed before spec 011 US4-4 / US7-1, "behaves exactly as today"):

- `test_lifecycle_invalid_stage_returns_400`: `stage=purchase` returns a WP_Error `invalid_stage` with status 400.
- `test_lifecycle_stage_is_case_folded`: `stage=Client_Won` is accepted and `event_name` is `client_won`.
- `test_lifecycle_non_object_body_returns_invalid_stage`: body `"x"` returns 400 `invalid_stage`.
- `test_lifecycle_oversize_body_returns_413_before_auth`: a body over 131072 bytes with no token returns `payload_too_large` 413.
- `test_lifecycle_body_token_accepted`: no header, body `token` correct, returns true.
- `test_lifecycle_header_token_with_special_chars_matches_body_path`: a stored token containing `%41` gives the same result for the header and body paths. This currently fails and documents the asymmetry.
- `test_lifecycle_admin_bypasses_disabled_flag`: `manage_options` true with `lifecycle_ingestion=0` returns true. This pins current behaviour or drives a decision.
- `test_lifecycle_response_shape_sent`: a collector 2xx gives `{success:true, skipped:false, detail:"sent", event_id, event_name}` and nothing else.
- `test_lifecycle_disabled_delivery_returns_200_skipped_disabled`: server-side delivery off gives `success:false, skipped:true, detail:"disabled"`.
- `test_lifecycle_duplicate_event_id_is_skipped`: a second identical call after success gives `detail:"duplicate_event"` with one HTTP attempt total.
- `test_lifecycle_auto_event_id_is_stable_across_key_order`: the same fields in a different JSON order give the same `event_id`. This currently fails.
- `test_lifecycle_auto_event_id_excludes_token`: a body token change does not change `event_id`. This currently fails.
- `test_lifecycle_event_id_over_128_chars_is_rejected_or_hashed`: a 200-character `event_id` gives a 400, or a stored id of at most 128 chars. Requires a decision.
- `test_lifecycle_terminal_4xx_does_not_invite_retry`: a collector 400 gives a non-5xx, or a documented 500 with `retryable:false`. Requires a decision.
- `test_lifecycle_2xx_error_body_does_not_invite_retry`: a collector 200 `{"error":"x"}` must not answer 500. This currently fails.
- `test_lifecycle_500_does_not_echo_collector_body`: the 500 message does not contain collector-supplied text.

Consent:

- `test_lifecycle_strict_consent_without_cookie_is_skipped`: strict mode, no cookie, gives 200 `consent_denied`, no queue row and no touch row.
- `test_lifecycle_body_consent_is_ignored`: body `consent:{marketing:true}` under strict mode still gives `consent_denied`.
- `test_lifecycle_cookie_header_consent_from_token_caller`: a `$_COOKIE['ct_consent']='granted'` token caller gets delivered. This pins today's behaviour, which spec 011 should accept or reject explicitly.
- `test_lifecycle_queued_under_strict_without_resolver_stays_unresolved`: after a retryable failure, a queue run leaves the row `consent_unresolved` and no send happens.

Spec 011 FR-007 / FR-012 (to land with T010 / T012):

- `test_lifecycle_crm_ingestion_disabled_rejects_valid_token`: `crm_ingestion.enabled=0` with a valid token gives 403 `lifecycle_disabled`, with no dispatch and no write.
- `test_lifecycle_token_caller_is_rate_limited`: request N+1 within the window gives 429 `rate_limited`; the admin caller is not limited.
- `test_lifecycle_stage_recorded_with_snapshot`: a known `lead_id` with `client_won`, 4200.5 EUR and an offset `occurred_at` gives `recorded:true` and a row carrying the click ID, click time and hashes.
- `test_lifecycle_duplicate_stage_returns_duplicate_true`: the same lead, stage and order_id gives `duplicate:true` and one row.
- `test_lifecycle_unknown_lead_returns_lead_not_found`: gives 200 `recorded:false, reason:"lead_not_found"`, and dispatch is unchanged.
- `test_lifecycle_invalid_occurred_at_value_currency_return_400`: these give `invalid_occurred_at`, `invalid_value` and `invalid_currency`.
- `test_lifecycle_provider_ref_replaces_lead_id`: `provider` plus `provider_ref` resolves the lead.
- `test_lifecycle_per_lead_and_table_ceilings`: the 9th stage row for one lead is refused; the table cap is honoured.
- `test_lifecycle_multisite_token_isolation`: site A's token is rejected on site B, and stage rows carry the right `blog_id`.

E2E (runtime proof):

- `tools/qa/e2e/lifecycle.sh`: a token POST against a throwaway WordPress with a stub collector asserts one collector hit, a queue row on a 503, and a 200 `consent_denied` under strict mode.

## 7. Spec 011 review notes

- **Decisions still open:**
  - Duplicate-restatement semantics (`spec.md:59`, `research.md:102`)
  - Gmail `+suffix` rule (`spec.md:97`)
- **Behaviours this audit found that the spec does not cover:**
  - the auto-`event_id` derivation (finding 7)
  - the 500-on-terminal semantics (finding 4)
  - consent via Cookie header (finding 5)
  - queued events stuck under strict consent (finding 6)
  - header/body token normalisation (section 2)
  - the admin flag bypass (`class-tracking-controller.php:922-924`)

  The US4-4 promise that the route "behaves exactly as today" freezes these unless the spec says otherwise.
- **FR-007 ("keep its auth")** matches the code: `manage_options` or token.
- **US7-1 ("answers byte for byte as today")** has no golden-response test to hold it to.

