# Event Pipeline

- **Audience**: contributors, maintainers, and reviewers
- **Canonical for**: browser-to-REST intake, webhook intake, lifecycle ingestion, dedup, and delivery flow
- **Update when**: intake stages, canonical event flow, dedup behavior, or delivery stages change
- **Last verified against version**: `1.8.5`

ClickTrail uses one unified event pipeline behind the admin UI, even though the data can enter the system from different sources.

## Intake Sources

There are five main intake paths:

1. browser attribution and browser events
2. form submission integrations
3. WooCommerce purchase dispatch
4. external provider webhooks
5. lifecycle updates from CRM or backend systems

## 1. Browser Attribution Flow

Primary script:

- `assets/js/clicutcl-attribution.js`

Responsibilities:

- read UTMs and supported click IDs from the URL plus referrer context from the pageview
- normalize attribution values
- infer organic, social, or referral source/medium from external referrers when tagged campaign signals are absent
- store first-touch and last-touch context
- populate supported form fields
- decorate approved outbound links
- support WhatsApp attribution append behavior

Cross-domain continuation can optionally use:

- `POST /clicutcl/v2/attribution-token/sign`
- `POST /clicutcl/v2/attribution-token/verify`

## 2. Browser Event Flow

Primary script:

- `assets/js/clicutcl-events.js`

Browser events currently include:

- site search
- file download
- scroll depth
- user engagement time thresholds
- one-time WordPress follow-up events such as `login`, `sign_up`, and `comment_submit`
- form start
- form submit attempt
- selected lead-gen CTA interactions
- WooCommerce storefront signals including `view_item`, `view_item_list`, `view_cart`, `add_to_cart`, `remove_from_cart`, and `begin_checkout` when the storefront-events flag is enabled
- thank-you page lead detection
- external message bridge events for supported embedded providers
- HubSpot embedded form outcomes (`lead`, `form_submit_failed`), see below

Flow:

1. event is created in the browser
2. consent is checked
3. event is pushed to `window.dataLayer`
4. if REST delivery is configured, a canonical event payload is posted to `/clicutcl/v2/events/batch`

## dataLayer push shape

Every dataLayer push made by ClickTrail's browser scripts (`ct_page_view` from `clicutcl-attribution.js`, `lead_submit` from its form listener, and every `pushEvent()` event from `clicutcl-events.js`) carries `datalayer_version: "2.0.0"` (same shape version as `clicktrail-js`, #135; source-present / runtime-unverified) and follows two rules:

- **Reserved Google tag fields are prefixed.** The Google tag (gtag.js / GA4) reads `session_id`, `client_id`, `user_id`, `session_number`, `engagement_time_msec`, `timestamp_micros`, `page_location` and `page_referrer` as its own fields, not as free event parameters. A GA4 Event tag that maps a dataLayer `session_id` sends it as `sid`, overrides the `_ga_<property>` session on the tag's first hit and writes it back into the cookie, so the GA4 session splits and conversions land in Unassigned. ClickTrail therefore pushes these keys as `ct_<name>` (`ct_session_id`, `ct_session_number`, `ct_engagement_time_msec`, ...); the renamed value wins over a caller key already named `ct_<name>`. The prefix is fixed (`ct_`); there is no setting. The list is `RESERVED_GOOGLE_TAG_FIELDS` in both scripts, kept equal by `tools/qa/ga4-session.test.js`. The `marketing_trail` envelope, `ct_attribution` and the canonical event posted to `/clicutcl/v2/events/batch` are not renamed: the server copy keeps its own `session_id`.
- **The canonical `page_view` is `ct_page_view`.** ClickTrail never pushes `event: "page_view"` (the Google tag sends its own); `marketing_trail.event_name` stays `page_view`. A catch-all GA4 Event tag keyed on `{{Event}}` must exclude `ct_page_view` or every navigation counts more than once.

**Funnel step `ct_thank_you_view` (spec 014, additive):** pushed to the dataLayer only, never to the server route or an adapter, after the consent gate, on the WooCommerce order-received page and the EDD receipt (inline PHP script, `event_id` `thank_you_view_<order_id>` / `thank_you_view_edd_<order_id>`, `thank_you = { context: 'order_confirmation', order_status, payment_state: 'paid' | 'unpaid', transaction_id }`) and on pages matched by `clicutcl_thank_you_matchers` (`clicutcl-events.js`, generated `event_id`, `thank_you = { context: 'lead_thank_you' }`). It carries `datalayer_version` but no value, items, identifiers, URL or path, once per order or path per tab (`ct_thankyou_view_*`). It is a funnel step, not a conversion: with `purchase_trigger = paid` a `purchase` counts when the order is paid (WooCommerce `woocommerce_payment_complete` / `woocommerce_order_status_changed`, EDD `edd_update_payment_status` for the server copy; the thank-you page pushes the browser copy only for a paid order), sharing `purchase_<order_id>`, the purchase lock and the `_clicutcl_tracking_sent` channel marker. See [INTEGRATIONS.md](../reference/INTEGRATIONS.md#conversion-semantics-purchase_trigger-spec-014).

Migration: GTM variables that read a flat `session_id` or `session_number` from a ClickTrail push (`session_id` and `session_number` were pushed flat before this change) must read `ct_session_id` / `ct_session_number`. The bundled starter kit maps neither. WooCommerce `purchase`, server events from `Events_Logger` and Ninja Forms pushes carry none of the reserved keys.

Woo list-view specifics:

- product loops, related products, upsells, cross-sells, widgets, and supported Woo blocks can resolve `item_list_name`
- list views fire once per detected container
- downstream add-to-cart events can inherit `item_list_name` and `item_list_index` when the click came from a tracked list
- when the richer Woo `dataLayer` contract is enabled, Woo browser events can also carry consent-aware `user_data` identifiers for GTM-first setups
- `view_cart` can come from the cart page itself, visible mini-cart surfaces, or supported drawer flows when the browser runtime can resolve the current cart payload from Woo blocks, fragments, or DOM cart rows

Form-success `lead` dedupe (source-present / runtime-unverified, #140):

- `markOnce(key, windowMs)` records a key and reports whether it is new; a repeat inside the window does not refresh it. `pushLeadOnce()` checks consent first (a denied attempt leaves no marker), then `markOnce()`, then `pushEvent('lead', ...)`; a dropped repeat is silent and never pushes `form_submit_failed`
- Contact Form 7 `wpcf7mailsent`: key `lead|cf7|<contactFormId>|<unitTag>`, 10 s window, so a double-fired hook or retried AJAX send is one `lead` while a different form or a different instance of the same form (different `unitTag`) still pushes
- generic external lead messages (`typeform-submit`, `clicutcl.lead`, ...): a message carrying an ID dedupes on that ID for the page's lifetime; one without an ID dedupes per provider inside the 10 s window
- HubSpot uses the same helper (see below); the thank-you page lead keeps its per-path `sessionStorage` marker

HubSpot embedded forms (source-present / runtime-unverified):

- listeners for HubSpot's documented `hs-form-event:on-submission:success` and `hs-form-event:on-submission:failed` window events are registered when the script loads, before consent resolves; they do nothing until the tracker exists, and every push still goes through the `pushEvent()` consent gate
- success pushes one `lead` with `form_provider: hubspot`, `form_id` from `event.detail.formId`, and `lead_context.provider: hubspot`; `event_id` is `hsform_<conversionId>` when `HubSpotFormsV4.getFormFromEvent(event).getConversionId()` returns one, otherwise `hsform_<formId>|<instanceId>|<page nonce>` (the nonce keeps the server dedup key unique across visitors, because instance IDs may repeat)
- failure pushes `form_submit_failed` (`submit_status: failed`), never `lead`
- a legacy `message` with `type: hsFormCallback` and `eventName: onFormSubmitted` pushes the same `lead` with `form_id` from the message `id`; it passes the same origin rule as the other external messages (same host or `clicutcl_iframe_origin_allowlist`), and other `hsFormCallback` event names are ignored
- a v4 event and a legacy message for the same form within 10 seconds, or a repeated dispatch of the same submission, produce one `lead`
- the browser never pushes `qualified_lead`; that stage stays on the HubSpot webhook and lifecycle routes
- writing attribution into HubSpot hidden fields is not implemented (blocked on live proof, `specs/003-hubspot-form-capture/tasks.md`)

## 3. Canonical Intake and Normalization

Controller:

- `includes/api/class-tracking-controller.php`

Key components:

- `CLICUTCL\Tracking\EventV2`
- `CLICUTCL\Tracking\Event_Translator_V1_To_V2`
- `CLICUTCL\Tracking\Identity_Resolver`
- `CLICUTCL\Tracking\Consent_Decision`

What happens:

- payloads are authenticated
- request limits are enforced
- canonical fields are normalized
- consent and identity rules are applied
- payloads are translated into the delivery event shape when needed

## 4. Form Submission Flow

Integrations:

- `includes/integrations/forms/*`

Flow:

1. ClickTrail injects or populates attribution where the form integration supports it
2. submitted attribution is logged to ClickTrail's form event table, once per entry: `Abstract_Form_Adapter::log_submission()` claims the key atomically (`Claim_Lock`) and checks `Dedup_Store` (destination `form_submission`, event name = provider) before writing, keeps the marker after a successful write and dispatch, and a repeat writes no second `form_submission` row and dispatches no second event, returning the first call's `event_id` (#140)
3. consent-aware identity is resolved from submitted form fields plus request context
4. the enriched server-side form event is dispatched through the shared delivery pipeline

Form dedupe key (`log_submission()`):

- providers with an entry ID (Gravity Forms, WPForms, Fluent Forms, Forminator, MetForm and SureForms when they stored an entry, Ninja Forms when its Save action stored a submission ID, JetFormBuilder when Save Form Record stored a record): `(site, provider, form_id, entry_id)`, held for a day
- providers without one (Contact Form 7, Elementor Forms Pro, Kadence Blocks Forms, JetFormBuilder without Save Form Record): **best-effort** `(site, provider, form_id, HMAC of the submitted ct_* attribution values plus the email/phone found in the posted data, 10 s time bucket)`, checked against the current and the previous bucket; the HMAC means no plain hash of an email or phone reaches the transient key or the event ID. A repeat within 10 to 20 seconds (the same or the previous bucket) is caught, simultaneous repeats serialize on a bucket-less claim even across a bucket boundary (for such a boundary case the loser's returned IDs may differ from the winner's; these providers ignore them), and a later repeat, or one whose posted `ct_*` values differ, counts as a new submission; two visitors posting identical values inside one bucket count as one
- the `event_id` is `form_` plus the first 32 hex characters of the key's `hash_hmac( 'sha256', ..., wp_salt( 'auth' ) )`, so it is the same on every call for an entry (and changes if the site's auth salt changes); `lead_id` is `lead_` plus it, matches the `clicutcl_events` row and the server-side event, and is not the ID of the browser `lead` push
- the claim makes simultaneous requests safe (#189): `Claim_Lock::acquire()` uses `wp_cache_add()` with a persistent object cache, otherwise a first-writer-wins `INSERT IGNORE` on the options table whose affected-row count decides the winner (core `add_option()` upserts, so it is not an atomic claim; same design as the WooCommerce thank-you lock), with a request-unique owner token, a 30 s stale takeover through a row-conditional delete of the exact stale value, and an owner-checked release. The loser writes nothing and returns the winner's deterministic `event_id` / `lead_id` with `duplicate` set. The winner keeps the dedupe marker only after the row is stored and the event dispatched and always releases the claim, so a failed or thrown attempt leaves nothing that suppresses a retry; sequential repeats (double click, retried AJAX, a hook firing twice) hit the marker. A winner that outlives the 30 s TTL can overlap a successor by design. Form checks do not count toward the dedup hit/miss stats
- consent is checked before the claim; a gated call claims and marks nothing

## 5. External Webhook Intake

Providers:

- Calendly
- HubSpot
- Typeform

Flow:

1. provider webhook hits `/clicutcl/v2/webhooks/{provider}`
2. provider signature is validated; for HubSpot v3, native Calendly and the ClickTrail relay the signed provider
   timestamp must fall inside the replay window (HubSpot v1 and Typeform carry no timestamp)
3. the signature replay cache rejects a repeat within the replay window
4. valid non-conversion events (Calendly cancellations, HubSpot types off the allowlist, unqualified HubSpot
   property changes) are acknowledged as `ignored`; the rest are mapped into canonical lead or booking events
5. event enters the same dispatcher path as browser-originated events

## 6. Lifecycle Update Intake

Route:

- `POST /clicutcl/v2/lifecycle/update`

Use case:

- let backend systems or CRMs report movement through lifecycle stages such as `qualified_lead` or `client_won`

Flow:

1. request passes the body-size cap, then either `manage_options` or, for token callers: the per-IP `lifecycle` rate limit, the `lifecycle_ingestion` flag and the "Enable lifecycle endpoint" setting (`lifecycle.crm_ingestion.enabled`), and the lifecycle token
2. stage is validated
3. canonical event is created
4. event enters dispatcher

## 7. WooCommerce Purchase Flow

Integration:

- `includes/integrations/class-woocommerce.php`

Flow:

1. attribution is saved on checkout
2. thank-you page pushes purchase event into `dataLayer`, always carrying `event_id` equal to the server purchase event ID (`purchase_<order_id>`) so browser and server copies dedupe (#139)
3. the optional richer Woo `dataLayer` contract can add consent-aware `user_data`
4. purchase identity is resolved from WooCommerce order data plus request context
5. purchase payload is sent into dispatcher as a server-side event
6. purchase trace snapshots are stored on the order for Diagnostics lookup
7. duplicate purchase sends are prevented with order meta

Woo milestone flow:

1. Woo order status hooks trigger `order_paid`, `order_refunded`, or `order_cancelled`
2. each milestone reuses the purchase payload builder and receives a deterministic event ID
3. trace snapshots are stored on the order before and after dispatch
4. per-milestone order meta is only written after a successful, skipped, or confirmed queued attempt, so queue retry remains the second line of defense without suppressing unqueued failures

### Ultimate Member registration flow

Integration:

- `includes/integrations/class-ultimate-member.php` (loaded only when `UM_VERSION` and `UM()` exist)

Flow (one registration through a UM registration form):

1. `um_submit_form_register` (priority 5) marks the request as a UM registration submit
2. UM inserts the user with `wp_insert_user()`; core `user_register` runs `Events_Logger::log_signup_event()`, which queues the browser `sign_up` follow-up cookie `ct_event_signup`; the filter `clicutcl_signup_event_id` gives it the ID `um_registration_<user_id>` because step 1 marked the request (any other registration keeps `signup_<uuid>`)
3. UM stores the submitted details and fires `um_registration_complete` (priority 10, before UM's own redirect at 100); a `null` form (user added from wp-admin) stops here
4. the integration checks consent (`Attribution_Provider::should_populate()`, and `Consent::marketing_allowed()` when consent is required); denied or undecided stops here, nothing is stored or dispatched
5. it claims `clicutcl_um_signup_lock_<user_id>` (`Claim_Lock`), stops when `_clicutcl_um_signup_sent` is already set, writes the allowlisted `_clicutcl_*` user meta from the cookie payload, and dispatches one `sign_up` event (`Dispatcher::dispatch()`, event ID `um_registration_<user_id>`, `form.platform` `ultimate-member`, identity from the user's email and the request IP/user agent) before releasing the claim in a `finally`
6. the next page the browser loads prints the `ct_event_signup` event with the same ID; `Dispatcher::dispatch()` deduplicates on destination, event name and event ID (`Dedup_Store`), so a browser `sign_up` posted through the events route after the server dispatch is expected to be skipped as `duplicate_event` (the harness saw one `sign_up` at the collector while the browser route was sent the same ID; it did not read the skip reason)

Precedence: the core `user_register` event is not suppressed (GTM setups keep their `sign_up` `dataLayer` push); it is aligned to the UM event's ID instead of being a second, differently identified event. A non-UM registration is unchanged. Denied consent produces neither the cookie event nor the server event.

Source-present / runtime-unverified except where `tools/qa/e2e/EVIDENCE-*.md` records a run.

## 8. Dispatch and Queue

Dispatcher:

- `includes/server-side/class-dispatcher.php`

Queue:

- `includes/server-side/class-queue.php`

Flow:

1. dispatcher validates environment, settings, endpoint, and consent
2. adapter is selected from the registry-backed allowlist
3. dedup check runs
4. send attempt happens
5. success is logged and dedup marker is stored
6. failures are logged and queued for retry when applicable

Queue behavior:

- cron hook: `clicutcl_dispatch_queue`
- interval: every 5 minutes
- batch size: pages of 10 due rows per run until none are due or the 45 s time budget (`clicutcl_queue_time_budget`) runs out
- max attempts: 5
- exponential backoff capped at 1 hour

## 9. Diagnostics and Debugging

Delivery diagnostics:

- setup checklist in Settings for rollout readiness
- conflict scan in Diagnostics
- recent dispatch buffer
- last error snapshot
- aggregated failure telemetry
- queue backlog stats
- Woo order trace lookup backed by stored order snapshots

Intake diagnostics:

- v2 event debug buffer during debug windows

## Important Runtime Distinction

If server-side delivery is disabled:

- attribution capture still works
- form enrichment still works
- WooCommerce order attribution still works
- browser events can still push to `dataLayer` when browser event collection is enabled
- queue processing and delivery dispatch do not run
