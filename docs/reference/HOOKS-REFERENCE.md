# Hooks Reference

- **Audience**: contributors, integrators, and maintainers
- **Canonical for**: public filters and actions exposed by the plugin
- **Update when**: a public hook is added, removed, renamed, or changes contract
- **Last verified against version**: `1.11.0` (every `apply_filters` / `do_action` name in `includes/`, `clicutcl.php`, and `uninstall.php` is listed)

This document lists the public custom hooks currently exposed by the active codebase.

## Frontend and Runtime Loading

### `clicutcl_should_load_events_js`

Type:

- filter

Purpose:

- override whether `assets/js/clicutcl-events.js` should load

Notes:

- this filter only affects asset loading
- the browser event collection capability gate still applies at runtime, so forcing the asset to load does not re-enable browser event listeners when collection is disabled in settings

Arguments:

- `bool $should_load_events`

### `clicutcl_thank_you_matchers`

Type:

- filter

Purpose:

- add extra thank-you page matchers for browser lead detection
- a matched page always pushes the `ct_thank_you_view` funnel step (`thank_you.context = lead_thank_you`, dataLayer only, once per path per tab); whether it also pushes the legacy `lead` follows the `thank_you_lead` setting (`always`, the default for existing installs; `fallback`, only when no form lead or form submit was seen in the tab, counting submits of a form plugin whose capture is off; `never`, the default for fresh installs). On the WooCommerce order-received page the script pushes no step of its own (PHP prints the `order_confirmation` step there)

Arguments:

- `array $matchers`

### `clicutcl_embed_allowed_domains`

Type:

- filter

Purpose:

- set the hosts whose iframe URLs `window.ClickTrail.decorateEmbedUrl()` may decorate with last-touch UTMs and one
  click ID

Arguments:

- `string[] $domains` bare host names from the **Embedded widget hosts** setting; exact match, https only; empty by
  default

### `clicutcl_iframe_origin_allowlist`

Type:

- filter

Purpose:

- extend the allowlist used for external embedded form message handling (inbound messages from iframes; it does
  not send attribution into iframes, see `clicutcl_embed_allowed_domains`)

Arguments:

- `array $origins`

Default:

- `calendly.com`, `typeform.com`, `hubspot.com`, `hsforms.net`; each entry also matches its subdomains

### `clicutcl_public_suffixes`

Type:

- filter

Purpose:

- list multi-label public suffixes (for example `github.io`) that ClickTrail never uses as a cookie `domain`

Notes:

- read by `Cookie_Scope::is_public_suffix()`, which is also what `Attribution_Cookie_Reissue` uses for the `Domain` of the server re-issued cookie (#141), so the script and the server always agree; a `registrable` or `custom` scope that lands on a listed suffix resolves to host-only with reason `public_suffix` (shown in Site Health and as `clicutcl_config.cookieScopeReason`)
- the default table covers common hosting suffixes; two-label suffixes whose first label is `co`, `com`, `net`, `org`, `gov`, `edu`, `ac`, `ne`, `or` or `me` (such as `co.uk`) are always treated as public

Arguments:

- `string[] $suffixes`

Example:

```php
add_filter( 'clicutcl_public_suffixes', function ( $suffixes ) {
	$suffixes[] = 'example.org';
	return $suffixes;
} );
```

### `clicutcl_ignored_referrer_hosts`

Type:

- filter

Purpose:

- list payment and hosted-checkout hosts whose referrals never update first- or last-touch attribution

Notes:

- passed to `assets/js/clicutcl-attribution.js` as `clicutcl_config.ignoredReferrerHosts`
- a referrer on a listed host or any subdomain of it counts like a same-site referrer: no first touch is created and the stored last touch (source, medium, referrer, channel, landing page, timestamp, click IDs) is left unchanged; UTMs and click IDs on the URL still form a touch
- defaults: `paypal.com`, `stripe.com`, `mollie.com`, `squareup.com`, `square.link`, `klarna.com`, `adyen.com`, `checkout.com`, `mercadopago.com`, `mercadopago.com.br`, `pagseguro.uol.com.br`
- card-issuer 3-D Secure / ACS hosts are not in the default list; add the ones you see in your referral reports, and any other hosted checkout your store redirects through; values are lowercased, a URL is reduced to its host, a leading `www.` is dropped, and anything that is not a dotted hostname is discarded
- this does not change GA4; add the same domains (including any card-issuer hosts you add here) to GA4's unwanted referrals (see [Payment provider limitations](INTEGRATIONS.md#payment-provider-limitations))

Arguments:

- `string[] $hosts`

Example:

```php
add_filter( 'clicutcl_ignored_referrer_hosts', function ( $hosts ) {
	$hosts[] = 'acs.examplebank.com';
	return $hosts;
} );
```

### `clicutcl_sensitive_query_keys`

Type:

- filter

Purpose:

- list the query parameter names removed from the landing page and referrer before they are stored

Notes:

- passed to `assets/js/clicutcl-attribution.js` as `clicutcl_config.sensitiveQueryKeys` and used by `Attribution_Provider::sanitize()` for `ft_`/`lt_` landing page and referrer values read from an existing cookie; `Server_Side\Event::normalize()` applies the same list to `page.referrer` and the marketing trail `landing_page` and `referrer`
- a parameter is removed when its lowercased name equals an entry or ends with `_<entry>`; `email` removes `email` and `user_email`, not `emailer`
- `utm_*` parameters, captured click IDs and paid markers are never removed, even if listed; the fragment is always dropped
- defaults: `email`, `e-mail`, `mail`, `phone`, `tel`, `mobile`, `token`, `access_token`, `id_token`, `auth`, `password`, `pass`, `pwd`, `secret`, `key`, `api_key`, `apikey`, `code`, `otp`, `session`, `sessionid`, `sid`, `signature`, `sig`, `nonce`, `ssn`, `card`, `iban`
- values are lowercased and trimmed; non-strings and empty values are discarded. Returning an empty array turns redaction off, which is not recommended
- see [Sensitive Query Redaction](../guides/SECURITY-PRIVACY.md#sensitive-query-redaction-232)

Arguments:

- `string[] $keys`

Example:

```php
add_filter( 'clicutcl_sensitive_query_keys', function ( $keys ) {
	$keys[] = 'jwt';
	return $keys;
} );
```

### `clicutcl_form_capture_enabled`

Type:

- filter

Purpose:

- decide whether one form plugin's submission hooks are registered

Notes:

- runs for each form adapter in `Form_Integration_Manager::activate_adapters()`; `$platform` is the slug written to `clicutcl_events` (`contact-form-7`, `elementor_forms`, `everestforms`, `fluentform`, `formidable`, `forminator`, `gravityforms`, `jetformbuilder`, `kadence_forms`, `metform`, `ninjaforms`, `sureforms`, `wpforms`), or an empty string when the adapter has none
- the default comes from `form_capture.<platform>` in `clicutcl_tracking_v2` (on when unset)
- returning `false` registers no submission hooks for that platform, so nothing is logged, deduplicated or dispatched for it; the Elementor `ct_*` hidden-field fill is part of those hooks and stops too. The browser events script also skips that platform's form events (the same filter feeds `clicutclEventsConfig.disabledForms`)

Arguments:

- `bool $enabled`
- `string $platform`

Example:

```php
add_filter( 'clicutcl_form_capture_enabled', function ( $enabled, $platform ) {
	return 'elementor_forms' === $platform ? false : $enabled;
}, 10, 2 );
```

## Consent

### `clicutcl_consent_defaults`

Type:

- filter

Purpose:

- override global Consent Mode defaults

Arguments:

- `array $global_defaults`
- `string $mode`

### `clicutcl_consent_region_defaults`

Type:

- filter

Purpose:

- override region-specific Consent Mode defaults

Arguments:

- `array $region_defaults`
- `string $mode`

### `clicutcl_request_country_code`

Purpose:

- supply an authoritative ISO 3166-1 alpha-2 country code (for example from a server-side GeoIP provider) for `geo` consent mode
- a valid two-letter code bypasses the request-header lookup entirely; this is the recommended source

Arguments:

- `$country` (`string`): pre-resolved country code, `''` by default

### `clicutcl_trust_geo_request_headers`

Purpose:

- opt in to trusting client-visible geo headers (`CF-IPCOUNTRY`, `X-Country-Code`, `GeoIP-*`) when no authoritative country code is supplied
- default `false`: these headers are spoofable unless a trusted edge strips and re-sets them, so an unknown country fails safe to requiring consent

Arguments:

- `$trust` (`bool`): default `false`

### `clicutcl_identity_fields_allowed`

Type:

- filter

Purpose:

- decide which identity fields may survive consent-aware resolution

Arguments:

- `array $allowed`
- `array $context`

### `clicutcl_render_server_attribution_values`

Type:

- filter

Purpose:

- let form adapters write the requesting visitor's attribution cookie into rendered form HTML (CF7 hidden
  fields, Gravity Forms `gform_field_value`, Fluent Forms hidden inputs, Elementor, WPForms, Everest Forms, Formidable Forms and Forminator hidden fields; MetForm is not
  filled at render, the filter has no effect on it);
  default `false` keeps every `ct_*` value empty so a page cache cannot serve one visitor's values to another
  (#152); return `true` only on sites without a full-page cache

Arguments:

- `bool $render` default `false`
- `string $platform` adapter platform name, for example `Contact Form 7`

Return:

- `bool`

### `clicutcl_identity_default_country`

Type:

- filter

Purpose:

- supply the ISO 3166-1 alpha-2 country used to complete a phone number posted without a country code
  before `Identity_Resolver` normalises it to E.164 and hashes it (#144); a non-empty return wins over the
  WooCommerce base country and the billing/order country on the event; return `''` to defer to those

Arguments:

- `string $country` (default `''`)
- `array $input` (identity input being resolved)
- `array $context`

## Event and Token Security

### `clicutcl_v2_token_ttl`

### `clicutcl_attribution_token_ttl`

### `clicutcl_v2_allow_subdomain_tokens`

### `clicutcl_v2_allowed_token_hosts`

### `clicutcl_v2_rate_window`

### `clicutcl_v2_rate_limit`

### `clicutcl_v2_token_nonce_limit`

Purpose:

- tune event intake token behavior, allowed hosts, rate limiting, and replay controls

`clicutcl_v2_token_nonce_limit` receives the allowance per window (`int`): the `token_nonce_limit` setting when above 0, otherwise the route default (120 for `events/batch`, 30 for `attribution-token/sign` and `whatsapp-ref`). It is counted per (token nonce, client IP, body `session_id`/`visitor_id`) in a fixed window of at most one hour; clamped to 0-5000, where returning `0` disables the cap. A request without a session id shares one per-(nonce, IP) bucket with ten times the allowance. Rejections answer 429 `nonce_replay_limited` and are counted in failure telemetry.

The rate-limit filters receive the route scope as their second argument: `events_batch`, `attribution_token_sign`, `attribution_token_verify`, `whatsapp_ref` (#145), `cookie_reissue` (the attribution cookie re-issue route, #141) and `lifecycle` (`lifecycle/update` token callers; administrators are not counted). The reference-code TTL follows the attribution retention (`cookie_days`). Three filters bound the table (#145):

### `clicutcl_whatsapp_ref_max_rows`

Maximum rows in `wp_clicutcl_whatsapp_refs` (default `50000`, minimum 1). At the ceiling `POST /clicutcl/v2/whatsapp-ref` first purges expired rows and, if the table is still full, re-counts and, if the table really is full, evicts only the oldest rows needed (at most 500 per request) before inserting; it answers 503 `whatsapp_ref_capacity` only when that eviction fails.

- `int $max_rows`

### `clicutcl_whatsapp_ref_max_per_visitor`

Maximum creations per (`visitor_id`, client IP) pair in a 24-hour window (default `20`, minimum 1); an empty `visitor_id` is counted on the IP alone. Beyond it the route answers 429 `whatsapp_ref_visitor_limit`.

- `int $max_per_visitor`

### `clicutcl_whatsapp_ref_max_per_ip`

Maximum creations per client IP in a 24-hour window (default `100`, minimum 1; since 1.13.0). Counted in a transient keyed on a keyed hash of the IP, never stored in the table. Beyond it the route answers 429 `whatsapp_ref_ip_limit` before any database write.

- `int $max_per_ip`

## Webhook Security

### `clicutcl_webhook_replay_window`

### `clicutcl_webhook_replay_protection`

### `clicutcl_external_provider_secret`

### `clicutcl_external_provider_enabled`

Purpose:

- control webhook replay behavior, provider enablement, and provider secret resolution

### `clicutcl_hubspot_v3_request_uris`

Type:

- filter

Purpose:

- add the public HubSpot target URL when a proxy rewrites the request path, so `X-HubSpot-Signature-v3` can be
  verified. Each candidate is tried with `hash_equals`; it still needs the secret, and the timestamp window and replay
  cache apply unchanged. HubSpot's listed percent-encodings are decoded in every entry

Arguments:

- `string[] $uris`: default `https://` + `Host` header + raw request URI, and `https://` + `home_url()` host (and
  port) + raw request URI when it differs
- `WP_REST_Request $request`

## Webhook Mapping

### `clicutcl_hubspot_qualified_lead_rule`

Type:

- filter

Purpose:

- choose which HubSpot contact property change counts as a `qualified_lead`; other property changes are ignored

Arguments:

- `array $rule` with `property` (default `lifecyclestage`) and `values` (default `marketingqualifiedlead`, `salesqualifiedlead`), compared case-insensitively

### `clicutcl_hubspot_webhook_event_types`

Type:

- filter

Purpose:

- choose which HubSpot subscription types the webhook route records. `contact.propertyChange` stays gated by
  `clicutcl_hubspot_qualified_lead_rule` and records `qualified_lead`; every other listed type records `lead`.
  Unlisted types (deletion, merge, restore, association change, privacy deletion, unknown) are acknowledged with 2xx
  `ignored` and no event

Arguments:

- `string[] $types` (default `contact.creation`, `contact.propertyChange`), compared case-insensitively; `_` and `.`
  are treated alike

## Lifecycle and Settings Security

### `clicutcl_lifecycle_token`

### `clicutcl_encrypt_settings_secrets`

Purpose:

- override lifecycle token resolution and secret-encryption behavior

## Proxies and Request Source

### `clicutcl_v2_trusted_proxies`

### `clicutcl_trusted_proxies`

Purpose:

- provide trusted proxy lists for request normalization; with a trusted `REMOTE_ADDR` the client IP is the rightmost untrusted `X-Forwarded-For` hop (an unreadable hop stops the walk at `REMOTE_ADDR`), or a valid `CF-Connecting-IP` only when `clicutcl_trust_cf_connecting_ip` is enabled (see [SECURITY-PRIVACY.md](../guides/SECURITY-PRIVACY.md))

### `clicutcl_trust_cf_connecting_ip`

Opt in to trusting `CF-Connecting-IP` when `REMOTE_ADDR` is a trusted proxy (default `false`; since 1.13.0). Enable only when the site is reachable exclusively through Cloudflare; left off, the header is ignored because a visitor can send it through any other trusted proxy, and the client IP is the rightmost untrusted `X-Forwarded-For` hop. See [SECURITY-PRIVACY.md](../guides/SECURITY-PRIVACY.md) (Trusted Proxies and Request Identity).

- `bool $trust`

## Diagnostics and Telemetry

### `clicutcl_v2_event_buffer_size`

### `clicutcl_v2_event_buffer_ttl`

### `clicutcl_diag_dispatch_buffer_size`

### `clicutcl_diag_buffer_ttl`

### `clicutcl_diag_last_error_ttl`

### `clicutcl_failure_telemetry_flush_interval`

### `clicutcl_failure_telemetry_bucket_limit`

### `clicutcl_failure_telemetry_ttl`

### `clicutcl_diag_attempt_buffer_size`

Purpose:

- tune diagnostic ring buffers, last-error retention, and failure-telemetry behavior

### `clicutcl_attribution_coverage_threshold`

Purpose:

- share of eligible WooCommerce orders (percent, clamped to 1-100, default `50`) that must carry attribution in the last 7 days before the Site Health test "ClickTrail: WooCommerce order attribution coverage" stops recommending action

### `clicutcl_attribution_coverage_min_orders`

Purpose:

- minimum eligible orders (consent-denied orders excluded) in the last 7 days before that Site Health test judges the share (minimum `1`, default `10`)

## Dedup and Queue Retention

### `clicutcl_v2_dedup_ttl`

### `clicutcl_queue_retention_days`

Purpose:

- control dedup-marker lifetime and queue retention during cleanup

### `clicutcl_queue_dead_letter_retention_days`

Purpose:

- retention in days for dead-letter queue rows (`status = 'failed'`), kept longer than ordinary rows so they stay replayable through Diagnostics
- default `30`; values below `clicutcl_queue_retention_days` are raised to it

Arguments:

- `$days` (`int`)

## Delivery Resilience

### `clicutcl_delivery_breaker_threshold`

Purpose:

- consecutive retryable live-send failures (network error, `408`/`425`/`429`, `5xx`) to one destination, inside the window, that open the circuit breaker; while open, `Dispatcher::dispatch()` skips the live send and queues the event (`meta.queued`, message `circuit_open`)
- default `5`; `0` disables the breaker
- terminal `4xx` rejections and skipped results never count; a delivery or a terminal rejection closes the breaker

### `clicutcl_delivery_breaker_window`

Purpose:

- seconds within which the threshold failures must fall to count as consecutive; default `60`

### `clicutcl_delivery_breaker_cooldown`

Purpose:

- seconds the breaker stays open; after it, one request (an atomic claim) sends a half-open probe, which closes the breaker on success or a terminal rejection and reopens it for another cool-down on a retryable failure; default `60`

### `clicutcl_queue_time_budget`

Purpose:

- wall-clock seconds one queue run may spend starting rows; the run fetches due rows 10 at a time until none remain or the budget is spent
- default `45`; clamped to `1` .. `Queue::LOCK_TTL / 2` (60) so a run plus one send timeout always ends inside the queue lock

## Miscellaneous

### `clicutcl_cookie_name`

Purpose:

- override the cookie name used by Site Health checks

### `clicutcl_preserve_data_on_uninstall`

Purpose:

- preserve plugin data during uninstall instead of deleting tables and options

## Public Custom Action

### `clicutcl_cleanup_batch_incomplete`

Purpose:

- fires when the daily cleanup stops before finishing a bounded batch, so the remainder is processed on the next run
- emitted for `woocommerce_order_meta`, `edd_order_meta` and `registration_user_meta` retention

Arguments:

- `$scope` (`string`): `woocommerce_order_meta` or `registration_user_meta`
- `$result` (`array`): batch result, including `remaining`

### `clicutcl_queue_pending_expired`

Purpose:

- fires when the daily cleanup deletes queue rows that were still pending (never delivered) at `clicutcl_queue_retention_days`; dead-letter rows keep their own retention and are not counted
- the same count is added to failure telemetry as `queue_expired_pending`
- not fired when nothing pending expired

Arguments:

- `$count` (`int`): pending rows deleted in this run (at most 1000 per run)

### `clicutcl_uninstall_order_meta_incomplete`

Purpose:

- fires during uninstall when ClickTrail WooCommerce order metadata could not all be removed in one pass

Arguments:

- `$result` (`array`): purge result, including `remaining`

### `clicutcl_uninstall_user_meta_incomplete`

Purpose:

- fires during uninstall when the registration attribution user meta (Ultimate Member, `_clicutcl_*`) could not all be removed in one pass

Arguments:

- `$result` (`array`): purge result, including `remaining`

### `clicutcl_failure_telemetry_remote`

Type:

- action

Purpose:

- receive aggregated delivery failure telemetry when remote telemetry is enabled

## Registrations

### `clicutcl_signup_event_id`

Type:

- filter

Purpose:

- change the event ID of the browser `sign_up` event that `Events_Logger::log_signup_event()` queues on core `user_register` (the `ct_event_signup` follow-up cookie)
- the Ultimate Member integration uses it to give that event the ID of its own server-side `sign_up` (`um_registration_<user_id>`) while one of its registration form submits is being processed, so a destination that deduplicates on event ID counts the registration once; every other registration keeps the generated `signup_<uuid>` ID

Arguments:

- `$event_id` (`string`): generated event ID
- `$user_id` (`int`): registered user ID

### Ultimate Member hooks ClickTrail listens to

Not ClickTrail hooks, listed because they are the integration's contract (verified against Ultimate Member 2.14.1 source, `includes/core/class-form.php` and `includes/core/um-actions-register.php`):

- `um_submit_form_register` (action, priority 5, no arguments read): marks the request as a UM registration form submit; fires for every submit after UM's validation hook ran (UM's own handler at priority 10 stops when there are errors), before it inserts the user
- `um_registration_complete` (action, priority 10, `$user_id`, `$args`, `$form_data`): fires after UM stored the submitted details and extra data; `$form_data` is `null` for a user added from wp-admin, which ClickTrail ignores. `$args` contains the submitted password and is never read.

## Form Submissions

### `clicutcl_form_submission_logged`

Type:

- action

Purpose:

- fires after `Abstract_Form_Adapter::log_submission()` wrote the `form_submission` row and dispatched the server-side event, so an add-on can copy the IDs into a CRM record or another entry store and match a closed deal back to the ClickTrail event (#143)
- fires once per entry: a deduplicated repeat of the same `(provider, form_id, entry_id)` (#140) does not fire it again, and it does not fire when consent or empty attribution stopped the log

Arguments:

- `$provider` (`string`): `gravityforms`, `wpforms`, `fluentform`, `formidable`, `forminator`, `ninjaforms`, `elementor_forms`, `contact-form-7`, `everestforms`, `metform`, `sureforms`, `jetformbuilder`, `kadence_forms`
- `$form_id` (`int|string`): provider form ID
- `$entry_id` (`int|string|null`): provider entry ID; `null` for Contact Form 7 and Elementor Forms (Pro), for a Ninja Forms form without a Save action, for a SureForms form that does not store entries, for Kadence Blocks Forms, and for a JetFormBuilder form without the Save Form Record action (with it, the record ID)
- `$event_id` (`string`): ClickTrail event ID (`form_<32 hex>`, an HMAC of the dedupe key, stable for an entry), also stored in `clicutcl_events.event_data.event_id` and sent as the server event's ID
- `$lead_id` (`string`): `lead_` + `$event_id` without a leading `evt_`. Derived from the server event ID, so it matches the `clicutcl_events` row and the server-side event; it is **not** the ID of the browser `lead` push, which is generated separately in the browser
- `$payload` (`array`): the attribution payload that was logged (no resolved identity)

Notes:

- Gravity Forms, WPForms, Fluent Forms, Everest Forms, Formidable Forms and Forminator (entry meta), MetForm and SureForms (entry `extras`) already write `ct_event_id` and `ct_lead_id` into their entry; use this action for Ninja Forms, Elementor Forms (Pro), Contact Form 7, JetFormBuilder, Kadence Blocks Forms and any other store
- source-present / runtime-unverified


## Easy Digital Downloads

### `clicutcl_edd_purchase_payload`

Type:

- filter

Purpose:

- filter the final EDD purchase payload before ClickTrail pushes it to the `dataLayer` and the server-side dispatcher
- returned arrays are merged over the defaults with `wp_parse_args()`; a non-array return keeps the defaults

Arguments:

- `$payload` (`array`): `event_name`, `event_id` (`purchase_edd_<order ID>`), `order_id`, `transaction_id`, `value`, `currency`, `items`, `attribution`, `identity`, `commerce`, `meta`, and `consent` when the order stored a snapshot
- `$order` (`EDD\Orders\Order`)

When it fires:

- on the first order receipt render that is allowed to emit a purchase (complete `sale` order, current marketing consent, request user agent not listed in `clicutcl_thank_you_bot_user_agents`, no `_clicutcl_tracking_sent` marker, dispatch lock won)
- there is no `clicutcl_order_attribution_saved` equivalent for EDD

## Thank-you and Receipt Purchase

### `clicutcl_thank_you_bot_user_agents`

Type:

- filter

Purpose:

- list the user-agent substrings that mark a WooCommerce order-received or EDD receipt request as a non-buyer client
  (crawler, link-preview fetcher, read-aloud agent)
- a matching request emits no `dataLayer` purchase, dispatches no server copy, takes no lock and leaves the
  `_clicutcl_tracking_sent` marker untouched, so the buyer's own later load still emits the purchase
- matching is a case-insensitive substring test against the current request's `User-Agent` header, never the order's
  stored checkout user agent; an empty or missing user agent is never treated as a bot
- non-string and empty entries are dropped; a non-array return disables the gate
- the filter does not affect the `interaction_type` stored on touch events; that uses the built-in list only
  (`Bot_Request::matched_default_token()`, spec 045)

Arguments:

- `string[] $tokens` defaults: `googlebot`, `bingbot`, `applebot`, `facebookexternalhit`, `twitterbot`,
  `linkedinbot`, `slackbot`, `telegrambot`, `discordbot`, `skypeuripreview`

When it fires:

- on each `woocommerce_thankyou` and `edd_order_receipt_before_table` render that passed the consent checks, before the
  marker read, retention check, lock, dispatch and print
- when the Diagnostics debug window is on, a gated request writes one `error_log` line (`thank_you_bot_gate`, surface,
  order ID, matched token) and nothing else from the request

Notes:

- do not add a token that also appears in a real buyer's in-app browser (for example `fban`, `fbav`, `instagram`,
  `line/`): that buyer's purchase would never be counted
- no read-aloud agent token is listed by default because its user agent could not be confirmed from a public source;
  add it here once seen in a request log

## WooCommerce

### `clicutcl_woocommerce_purchase_payload`

Purpose:

- filter the final purchase payload before ClickTrail pushes it to the `dataLayer` and the server-side dispatcher
- returned arrays are merged over the defaults with `wp_parse_args()`; a non-array return keeps the defaults

Arguments:

- `$payload` (`array`)
- `$order` (`WC_Order`)

### `clicutcl_woocommerce_paid_statuses`

Purpose:

- with `purchase_trigger = paid`, the order statuses at which a WooCommerce `purchase` counts (browser copy on the thank-you page, server copy from the paid hooks)
- default `wc_get_is_paid_statuses()` (`processing`, `completed`, itself filterable with WooCommerce's `woocommerce_order_is_paid_statuses`); return `array( 'completed' )` to stop counting cash on delivery at `processing`
- does not change `order_paid`, which keeps WooCommerce's own list

Arguments:

- `$statuses` (`string[]`, slugs without the `wc-` prefix)

### `clicutcl_woocommerce_purchase_created_via`

Purpose:

- with `purchase_trigger = paid`, the `$order->get_created_via()` values whose orders count as a `purchase`
- default `checkout` (classic checkout) and `store-api` (block checkout); add a gateway's own value if it creates orders itself. Renewals (`subscription`), `admin`, `rest-api` and empty values emit `order_paid` only

Arguments:

- `$values` (`string[]`)
- `$order` (`WC_Order`)

### `clicutcl_woocommerce_order_milestone_payload`

Purpose:

- filter an order-status milestone payload before dispatch (same merge behavior as the purchase filter)

Arguments:

- `$payload` (`array`)
- `$order` (`WC_Order`)
- `$event_name` (`string`)
- `$source_hook` (`string`): the WooCommerce hook that triggered the milestone

### `clicutcl_woocommerce_order_refund_payload`

Purpose:

- filter the `order_refund` payload before dispatch (same merge behavior as the purchase filter)

Arguments:

- `$payload` (`array`)
- `$order` (`WC_Order`)
- `$refund` (`WC_Order_Refund`)

### `clicutcl_order_attribution_saved`

Type:

- action

Purpose:

- notify local connectors after ClickTrail has written consent-permitted
  attribution metadata to a WooCommerce order

Arguments:

- `\WC_Order $order` — the order containing the ClickTrail metadata

When it fires:

- after the first-party cookie or nonce-verified `ct_*` checkout fallback has
  been normalized and written
- only when at least one attribution value is available; the separate
  `_clicutcl_consent` snapshot does not trigger this action by itself

Contract:

- read the canonical `_clicutcl_*` order metadata; do not rewrite it
- `_clicutcl_ft_*` is first touch, `_clicutcl_lt_*` is latest touch, and
  provider click IDs keep their provider-specific names
- `_clicutcl_visitor_id` and `_clicutcl_session_id` are pseudonymous join keys,
  not identity proof
- this action is a local handoff signal. It is not confirmation of provider
  delivery, payment, conversion, authorization, or reconciliation
- denied or unresolved required consent suppresses attribution metadata and
  this action, while `_clicutcl_consent` still records the checkout snapshot

## Gravity Forms

### Notes about the GF integration

**Entry meta scope (M-4):** the GF adapter declares the full `ct_*` attribution key set as Gravity Forms entry meta for **all forms**, regardless of the per-form tracking toggle. This is a metadata declaration only: it makes the columns available to GF's entry-list picker, exporter, and merge-tag UI. Actual values are written on `gform_entry_created`, before notifications are sent (`ct_event_id` and `ct_lead_id` on `gform_after_submission`), and gated by the per-form toggle (`clicutcl_gf_tracking_enabled` filter), so disabled forms produce empty entries with no `ct_*` values.

**Channel labels are stored data, not UI strings (M-5):** values like `"Google Ads"`, `"Microsoft Ads"`, `"Gemini"`, `"ChatGPT"`, `"Unknown"`, etc. are persisted to `ct_ft_channel` and consumed by reports, exports, and downstream automations. They are **deliberately not wrapped in `__()`** — a Portuguese site and an English site must record the same label for the same source so cross-locale reporting is consistent. If you want to localise the display in a single context, use `clicutcl_gf_channel_label` (overrides the stored value) or transform it at the reporting layer; do not translate it via WordPress text domain.

### `clicutcl_gf_tracking_enabled`

Type:

- filter

Purpose:

- override whether attribution tracking is enabled for a specific Gravity Forms form

Arguments:

- `bool $enabled` — current state (per-form meta when set, otherwise global `gf_tracking_default_enabled` option)
- `int $form_id`
- `array|null $form` — full form object when available

Notes:

- returning `false` suppresses all `ct_*` entry meta writes, merge tag population, and field pre-population for that form

### `clicutcl_gf_channel_label`

Type:

- filter

Purpose:

- override the resolved channel label before it is stored as `ct_ft_channel` / `ct_lt_channel` entry meta, and before it fills a `ct_channel` / `ct_source_summary` dynamic-population input (#259)

Arguments:

- `string $channel` — computed label (e.g. `"Google Ads"`, `"ChatGPT"`, `"Unknown"`)
- `array $payload` — full attribution payload at submission time
- `array $entry` — Gravity Forms entry object; an empty array for the `ct_channel` / `ct_source_summary` call, which runs at `gform_pre_submission` before the entry exists
- `array $form` — Gravity Forms form object

Notes:

- an empty return falls back to `Unknown`

### `clicutcl_gf_merge_tag_value`

Type:

- filter

Purpose:

- override the raw value resolved for any `{clicutcl_*}` merge tag before formatting is applied

Arguments:

- `string $value` — raw meta value (may be empty string)
- `string $tag` — merge tag key without braces (e.g. `"clicutcl_channel"`, `"clicutcl_click_id"`)
- `array $entry` — Gravity Forms entry object
- `array $form` — Gravity Forms form object

### `clicutcl_gf_merge_tag_formatted_value`

Type:

- filter

Purpose:

- override the formatted value for any `{clicutcl_*}` merge tag after escaping and encoding are applied

Arguments:

- `string $formatted` — value after `esc_html` / `urlencode` / `nl2br` as requested by the notification context
- `string $tag` — merge tag key without braces
- `array $entry` — Gravity Forms entry object
- `array $form` — Gravity Forms form object
- `bool $url_encode`
- `bool $esc_html`
- `string $format`

### `clicutcl_gf_merge_tag_default_value`

Type:

- filter

Purpose:

- supply a fallback string when a `{clicutcl_*}` merge tag resolves to an empty value

Arguments:

- `string $default` — empty string by default
- `string $tag` — merge tag key without braces

### `clicutcl_queue_consent_snapshot`

Filter arguments: `?array $snapshot` (default `null`), `array $queued_event`.
Return a current versioned consent snapshot from an authoritative durable record
matched to the queued event's subject (for example its `meta.session_id` or
`identity.hashed_email`). The integration owns the subject lookup and must include
later withdrawals. Never return the queued event's historical consent or the
current HTTP request's cookie as current authority. Unknown subjects return `null`.

ClickTrail does not provide a built-in durable subject-consent registry. Under
strict or geo consent policy, retries require this integration: absent, malformed,
unresolved, or expired authority defers the row for five minutes without consuming
transport attempts, subject to existing queue retention. Explicit denial marks the
row failed; a current unexpired grant allows delivery. Worker geography is ignored.
Consent-disabled or relaxed sites preserve delivery without this lookup.

Queued WooCommerce and EDD order events are no exception: the order's checkout
snapshot decides only their first send, and the copy it carries on the queued row
is not authority. A queued server `purchase` or WooCommerce order milestone already
counts as sent for the order (its marker is set), so nothing dispatches it again.
Under strict or geo consent without this integration such a row is never
delivered, and queue retention (`clicutcl_queue_retention_days`, default 7 days)
removes it.

`clicutcl_dispatch_in_environment` applies equally to initial and queued sends:
local/development environments block delivery unless explicitly overridden.

## WordPress core hooks ClickTrail attaches to

Core hooks, not ClickTrail hooks: listed so the places where plugin state leaves ClickTrail's own screens are on record. ClickTrail adds no filter or action of its own for them.

### Abilities API

Core actions of the Abilities API (WordPress 6.9 and later, confirmed in `php-stubs/wordpress-stubs` 7.2.0 and the 6.9 source). `CLICUTCL\Abilities\Registrar::register()` attaches them at plugin load (through `Services\Surfaces::boot()`), only when both `wp_register_ability()` and `wp_register_ability_category()` exist:

- `wp_abilities_api_categories_init` (action, priority 10) -> `Registrar::register_category`: registers category `clicktrail`
- `wp_abilities_api_init` (action, priority 10) -> `Registrar::register_abilities`: registers one `clicktrail/*` ability per read-only catalog operation

Both callbacks register nothing while the feature flag `abilities_enabled` is off (the default). ClickTrail adds no action or filter of its own for abilities. See [ABILITIES.md](ABILITIES.md).

### WP-CLI

- `init` (action) -> `CLICUTCL\CLI\Commands::add_commands` (priority 10), attached by `Commands::register()`; it adds the `wp clicktrail` commands with `WP_CLI::add_command()`. Attached at plugin load (through `Services\Surfaces::boot()`) only inside a WP-CLI process; outside WP-CLI nothing is attached. See [WP-CLI.md](WP-CLI.md).

### Site Health

- `site_status_tests` (filter, priority 10) → `SiteHealth::add_tests`: adds the ClickTrail direct tests. Five of them render the read-only services of `CLICUTCL\Services` (`clicutcl_capture_evidence`, `clicutcl_form_mapping`, `clicutcl_integration_evidence`, `clicutcl_consent_verification`, `clicutcl_delivery_backlog`); `clicutcl_form_mapping` and `clicutcl_integration_evidence` set `skip_cron`. See `docs/guides/OPERATIONS-RUNBOOK.md`, "Site Health tests".
- `debug_information` (filter, priority 10) → `SiteHealth::add_debug_information`: adds the `clicktrail` section to Tools > Site Health > Info for a caller that passes `Services\Access` (`manage_options`, or the WP-CLI runtime) and returns `$info` unchanged otherwise (also when it is not an array). At most 30 fields; the endpoint host and the last delivery error are marked `private`, so "Copy site info to clipboard" leaves them out.
