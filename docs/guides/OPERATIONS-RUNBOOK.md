# Operations Runbook

- **Audience**: maintainers, support engineers, and reviewers
- **Canonical for**: activation checks, queue behavior, diagnostics, and common failure handling
- **Update when**: operational troubleshooting, queue behavior, diagnostics surfaces, or recovery steps change
- **Source baseline**: plugin code `1.9.0`, commit `a45aa9e`
- **Runtime verification**: structural smoke only; live WordPress/queue/provider operations were not exercised in the 2026-08-19 audit

## Current release boundary

This runbook documents source-observed operations, not a production safety certificate. Before the next runtime
release, test consent withdrawal immediately before queue retry, Woo order-meta and Ultimate Member user-meta purge/export/erase/uninstall,
provider error responses, and sGTM preview URL rejection. The current queue path and purge scope remain release
gates; do not interpret a visible Diagnostics result or a successful HTTP smoke check as proof of complete
privacy deletion or exactly-once delivery.

## Activation and Boot

On activation, ClickTrail:

1. creates or updates `clicutcl_events` and `clicutcl_queue`
2. writes DB readiness flags
3. seeds advanced settings defaults if missing
4. schedules:
   - `clicutcl_daily_cleanup`
   - `clicutcl_dispatch_queue`

Both schedules self-heal while the plugin is active: every request re-creates a missing event
(`Cleanup::ensure_schedule()`, `Queue::ensure_schedule()`). This covers a lost cron entry and the sites
of a network activation that never ran the activation hook.

## Deactivation

On deactivation, ClickTrail clears:

- `clicutcl_daily_cleanup`
- `clicutcl_dispatch_queue`

## First Operational Checks

After enabling the plugin, validate:

1. `ClickTrail > Settings` loads and saves correctly
2. the setup checklist reflects the intended rollout state
3. attribution is captured from a test URL with UTMs
4. a supported form receives attribution fields
5. if WooCommerce is active, a test order stores attribution
6. if sGTM mode is enabled, the Events-tab preview checks can reach the configured loader and collector URLs
7. if server-side delivery is enabled, `Diagnostics > Endpoint Test` succeeds

From a shell, `wp clicktrail doctor --format=json` runs the same checks in one read-only report and exits 2
when it finds a critical problem; add `--fail-on=attention` to also stop on anything that needs attention (for
example in a deploy script after a plugin update). `wp clicktrail status`, `tracking health`, `delivery health`
and `repair plan` (proposals only) are the narrower commands. See [WP-CLI.md](../reference/WP-CLI.md).

## Health and Visibility Surfaces

Primary operational surfaces:

- `ClickTrail > Diagnostics`
- `ClickTrail > Logs`
- dashboard widget
- Site Health tests

Diagnostics exposes:

- endpoint test
- conflict scan
- read-only attribution readiness analysis
- settings backup export and restore
- Woo order trace lookup
- WooCommerce order attribution coverage (WooCommerce only; hidden without orders): "x of y orders carry attribution" for the last 7 and 30 days. Real orders only: refunds and Checkout-block drafts are not counted. Consent-denied orders are counted separately and left out of y. A Site Health test recommends action when fewer than 50% of the last 7 days' eligible orders carry attribution (judged from 10 eligible orders). Common causes are full-page caching, a script optimizer, and a theme or checkout change; run the conflict scan next. Buyers who only ever arrived direct (no UTM, click ID or external referrer), orders not placed at checkout (admin, REST, renewals) and orders whose consent snapshot was removed by retention cleanup count as without attribution, so a store with mostly such orders can sit below the threshold while capture works. The figures are cached for 5 minutes and orders created before ClickTrail was active count as without attribution
- queue backlog
- last error
- debug logging state
- recent dispatches
- failure telemetry
- local purge action

Settings also exposes:

- read-only setup checklist
- sGTM preview checks and destination template hints in the Events tab

### Site Health tests

Tools > Site Health lists every ClickTrail test with a "ClickTrail" badge. Five older tests (caching, FlyingPress, admin heartbeat, attribution cookie, conversion semantics) returned no `test` key before this release, so WordPress counted them in the weekly check behind the dashboard "Site Health Status" widget but did not list them; they are now listed.

Five tests render the read-only services (`docs/reference/APPLICATION-SERVICES.md`) and read nothing else. Each description ends with one of two sentences:

- "Seen on this site.": the statement rests on something ClickTrail stored here (a conversion, an order count, a queue row).
- "Based on settings and installed plugins; not yet seen on this site.": the statement rests on settings and detected plugins only. An active form plugin with capture switched on is not proof that a submission was captured.

| Test | Reads | Status | Next step |
|---|---|---|---|
| `clicutcl_capture_evidence` | tracking health | `good` when a stored conversion carries campaign data (a source with a medium or campaign) or a recent WooCommerce order carries a first-touch source or click ID; `good` with "No conversions recorded yet" on a site without conversions; `recommended` when conversion storage is not ready, or when conversions are stored and none carries campaign data (see the note below) | Submit a test conversion from a tagged URL and open ClickTrail > Conversions |
| `clicutcl_form_mapping` | form inspection | `recommended` when a supported builder has ClickTrail capture off or an inspected form has no `ct_*` field (read from the builder and form data as well as the findings, so a problem past the service's 20-finding cap still counts); `good` for partly connected forms, connected forms or no supported builder | Connect the fields in Settings > Forms > Form field setup or in Diagnostics |
| `clicutcl_integration_evidence` | integrations | `recommended` when an integration is detected with capture off; `good` with "detected, not runtime-tested" when it is on but no conversion from it is stored | Submit a test conversion and check ClickTrail > Conversions |
| `clicutcl_consent_verification` | consent check | `recommended` when the consent source does not match the detected consent plugin, or a consent plugin is active with Consent Mode off; otherwise `good`, with "needs verification" while Consent Mode is on | Verify in a browser with consent denied and granted |
| `clicutcl_delivery_backlog` | delivery health | `good` while server-side delivery is off; `recommended` when the queue table is not ready, deliveries are due past the retry interval, the endpoint is empty, no scheduler runs the queue, or rows failed after all retries | Check WP-Cron and the queue in Diagnostics |

- "No conversions recorded yet" is `good` on purpose: a fresh install or a quiet site has nothing to fix. The test turns `recommended` only when a conversion is stored and none carries campaign data. The tracking-health envelope says which with `data.conversions_seen`; `tracking.no_attributed_conversion` is raised only when it is true. If an envelope ever lacks the field, the test cannot tell the two apart and shows "No stored conversion carries campaign data yet" as `good`, with a sentence saying ClickTrail cannot tell yet whether any conversion is stored; it is never `recommended` in that state.
- Capture evidence cannot tell a click ID from UTM parameters: no separate click-ID signal is stored with conversions, so "campaign data" means a source with a medium or campaign. The WooCommerce order count combines first-touch source and click ID. A click-ID-specific check needs a stored signal of its own.
- The admin heartbeat and attribution cookie tests are informational and `good` in every state. The weekly cron check never carries a cookie, an administrator rarely arrives from a tagged link, and the heartbeat only records that a ClickTrail admin screen was opened, so a `recommended` there could not be cleared. Capture evidence and order coverage are the signals for missing attribution.
- Counts: the Status tab gains the five tests; the weekly check gains three of them (`clicutcl_form_mapping` sets `skip_cron` because it reads every form of each builder, and `clicutcl_integration_evidence` because it reads the distinct integration keys of every stored conversion, a scan no index covers that took about 1 s at 300,000 touch rows and about 4 s at 1.2 million; it still runs on every Tools > Site Health page load, as `wp clicktrail integrations list` and `doctor` run it). The cookie and heartbeat tests no longer count as recommended.
- The caching test reads the same detection as the conflict scan, so it now also names NitroPack, SiteGround Optimizer and W3 Total Cache. Without the compatibility service it reads `Setup_Detector::detect_caching()` directly.
- A test whose service fails shows "ClickTrail check could not run" (`recommended`) and no error text; the other tests still run.

Checked with PHPUnit and seeded service results only (`tests/unit/SiteHealthServiceTestsTest.php`); not run on a live site.

### Site Health > Info

Tools > Site Health > Info has a "ClickTrail" section for administrators (`manage_options`); other users and requests do not get it. It is built from the status, compatibility and delivery-health services, at most 30 fields:

- version, database schema (`7 (expected 7)`), table readiness, feature flags that are on, client-side fallback, Consent Mode, cross-domain links, WhatsApp attribution, GTM mode, surfaces that failed to register (count)
- Abilities API, caching and optimization plugins, FlyingPress, call tracking, WooCommerce (with HPOS state), Action Scheduler, persistent object cache
- server-side delivery on/off, adapter, endpoint host (private), queue counts, oldest due delivery (seconds), scheduler, last error code and time, last error message (private)

The two private fields are shown on the screen but left out of "Copy site info to clipboard". The section holds no credential or credential length, no URL path or query string, no visitor, session, event, order or user identifier, no IP address, e-mail address or phone number, no form title and no stored source, medium, campaign or landing path. The copied report uses a locale-independent form of each value (`true`, `false`, numbers, keys), so it reads the same on a translated site.

Checked with PHPUnit, seeded results and the marker site of the services tests (`tests/unit/SiteHealthDebugInformationTest.php`); not run on a live site.

## Queue Behavior

Queue class:

- `CLICUTCL\Server_Side\Queue`

Defaults:

- cron hook: `clicutcl_dispatch_queue`
- interval: every 5 minutes
- per run: due rows fetched 10 at a time until none remain or the time budget is spent (default 45 s, filter `clicutcl_queue_time_budget`, capped at half the 120 s lock TTL); each row is attempted at most once per run
- max attempts: 5
- lock: option row `clicutcl_queue_lock` (not a transient; see [Stuck queue lock](#stuck-queue-lock))

Retries use exponential backoff and stop after max attempts.

Delivery circuit breaker: after 5 consecutive retryable live-send failures to one destination
within 60 s, `Dispatcher::dispatch()` stops calling the collector for 60 s and queues events
directly (`last_error` / failure telemetry code `circuit_open`; `circuit_opened` counts each trip).
After the cool-down one request sends a probe; success or a terminal `4xx` closes the breaker, a
retryable failure reopens it. Healthy collectors are unaffected. Tune or disable (threshold `0`)
with the `clicutcl_delivery_breaker_*` filters in `HOOKS-REFERENCE.md`. The queue worker itself
does not consult the breaker; it relies on its backoff.

Webhook and lifecycle routes return `200` with `queued: true` when the live send failed but the
event was queued, so providers do not resend; `500` means it was neither delivered nor queued.

If queue rows report `consent_unresolved`, configure the subject-bound
[`clicutcl_queue_consent_snapshot`](../reference/HOOKS-REFERENCE.md#clicutcl_queue_consent_snapshot)
resolver against your durable consent authority. ClickTrail has no built-in subject
registry; cron cookies and historical event grants cannot establish current consent.
Unresolved rows stay pending, retry after five minutes, and retain their attempt
count until the normal retention cleanup. Each queue run that defers a row for this reason adds
one `queue_consent_unresolved` to failure telemetry, so the stall is visible in Diagnostics.
Explicit withdrawal becomes
`consent_denied`; expired or invalid authority stays unresolved. Strict and geo modes
require this lookup independently of the worker's location. Local/development
workers leave queued rows untouched unless the environment override allows sending.

The queue is also used to enrich Diagnostics Woo order-trace lookups with current retry state for a stored `event_name` plus `event_id`.

Woo purchase and milestone sent markers are only written after a successful, skipped, or confirmed queued attempt. If a Woo order trace shows an error with no matching queue row, the order-level sent marker should remain unset and the event can be retried by the original hook path.

### Dead-letter rows and replay

A row that failed five times, got a non-retryable result, or hit an explicit `consent_denied` snapshot is kept with
`status = 'failed'` (dead-letter) instead of being deleted. Diagnostics shows the count as "Failed (dead-letter)".
Row lifecycle and columns: [DATA-MODEL.md](../architecture/DATA-MODEL.md#wp_clicutcl_queue).

To replay:

1. Fix the cause first (endpoint, adapter, collector credentials, consent resolver). A replayed row goes back to
   `failed` after five more retryable failures, or at once on a non-retryable result or an explicit `consent_denied`
   snapshot.
2. Click "Retry Failed Deliveries" in Diagnostics. It calls `Queue::requeue_failed()`, which resets up to 50
   `failed` rows (oldest first) to `pending` with `attempts = 0`, due now. The button is disabled when there are no
   failed rows. Click again for more than 50 rows. From code: `\CLICUTCL\Server_Side\Queue::requeue_failed( $limit )`
   accepts 1 to 500. Rows queued for the adapter configured now are switched to the endpoint configured now, so a
   corrected Collector URL takes effect. Rows queued for another adapter keep their stored endpoint, and so does every
   row while no endpoint is configured.
3. The next queue run (every 5 minutes) sends them. Rows for an event the destination dedup already marked as sent
   are deleted without a send.

Retention runs on `created_at`, which a replay does not reset: a replayed row older than `clicutcl_queue_retention_days`
(default 7) is deleted by the next daily cleanup if it is still `pending`. Replay older dead-letter rows shortly
before a queue run and confirm they leave the queue. Dead-letter rows are deleted after
`clicutcl_queue_dead_letter_retention_days` (default 30).

### Stuck queue lock

The lock is the option row `clicutcl_queue_lock` (not a transient), holding the unix time the current run took it.
A run that cannot take the lock does nothing. Check it with `wp option get clicutcl_queue_lock`:

- no row: no run holds the lock
- a time less than 120 s old (`Queue::LOCK_TTL`): a run is in progress, or one died very recently; wait
- a time more than 120 s old: the holder died. The next run takes the lock over automatically; no action needed
- a value that is not a unix time (for example `0`): never expires; delete it with
  `wp option delete clicutcl_queue_lock` while no queue run is active

The queue does not run at all while server-side delivery is disabled, and workers in a `local` or `development`
environment leave rows untouched unless `clicutcl_dispatch_in_environment` allows sending. In Diagnostics, "Max Attempts in Queue" and
"Oldest Next Attempt" include dead-letter rows; use "Pending Events" and "Due Now" to judge a backlog.

## Common Failure Patterns

## 1. Cached pages or delayed JS break form enrichment

Symptoms:

- hidden attribution fields stay empty

Checks:

- confirm `clicutcl-attribution.js` loads
- confirm consent has been granted when required
- confirm client-side fallback is enabled
- inspect whether the form appears after page load

Typical fixes:

- leave client-side fallback enabled
- leave dynamic-content watching enabled
- exclude ClickTrail scripts from aggressive delay or merge rules
- FlyingPress: it has no filter for Delay JavaScript, so ClickTrail cannot exclude itself. With FlyingPress active, Site Health ("ClickTrail: FlyingPress Delay JavaScript", recommended) and the Diagnostics conflict scan warn and name the keywords. Add `clicutcl` and `clicktrail-consent-mode` under FlyingPress > Optimization > JavaScript > Delay JavaScript > Exclude keywords, then purge the cache. The warning shows whenever FlyingPress is active because its Delay JavaScript setting and exclusion list are not readable; it does not clear after you add the keywords
- purge cache and retest

## 2. Consent prevents attribution or events

Symptoms:

- no attribution stored
- no browser events pushed through the expected flow

Checks:

- current consent mode setting
- CMP source
- resolved consent cookie state

Typical fixes:

- verify whether the site should be in `strict`, `relaxed`, or `geo`
- confirm the CMP bridge is actually resolving

## 3. Browser events appear in `dataLayer` but not in delivery

Symptoms:

- events show up client-side, but no server-side attempts happen

Checks:

- `Events > browser event collection`
- `Delivery > Enable server-side delivery`
- endpoint URL
- diagnostics health summary

Typical explanation:

- browser collection and `dataLayer` usage can work even when delivery transport is off

## 4. Browser event collection is off, but attribution still works

Symptoms:

- attribution capture still works
- forms still receive attribution
- no browser event listeners are active
- no browser-generated events appear in `dataLayer`

Explanation:

- the browser event collection toggle only controls `assets/js/clicutcl-events.js`
- attribution capture remains a separate capability

## 5. Queue backlog grows and does not drain

Symptoms:

- pending rows increase
- due-now count stays high

Checks:

- endpoint health
- WP-Cron activity
- stale queue lock
- adapter and endpoint validity
- failure telemetry: `circuit_open` (collector down, live sends are being queued), `queue_consent_unresolved` (strict/geo consent with no `clicutcl_queue_consent_snapshot` resolver), `queue_expired_pending` (rows reached retention undelivered)

Typical fixes:

- ensure WP-Cron runs on low-traffic environments
- correct endpoint or adapter mismatch; rows still `pending` keep the endpoint they were queued with, so a corrected
  URL reaches them only after they fail and are replayed
- a lock left by a crashed worker is taken over by the next run after 120 s; see [Stuck queue lock](#stuck-queue-lock)
- replay dead-letter rows once the cause is fixed; see [Dead-letter rows and replay](#dead-letter-rows-and-replay)

## 6. A booking or lead shows an older ad click

Symptoms:

- a CRM record carries `gclid` from an earlier Google visit although the visitor last came from another platform

Checks:

- read `attribution_selected_click_id` (and its reason) on the form entry, order meta or dispatched event; it is the
  newest ad click across platforms (D3). Top-level `gclid`, `fbclid`, ... each hold the newest click per platform
- in the browser, `localStorage['attribution']` holds the envelope whose `data.click_id_history` lists the clicks in
  order (50 newest, browser-only; not returned by `ClickTrail.getData()`)
- for Calendly, `salesforce_uuid=ct1;<key>=<value>` names the click sent: the selected click, or none. The fixed
  Google-first order only applies to attribution saved before 1.10.5, which has no selection

Typical fixes:

- map downstream systems to `attribution_selected_click_id` rather than pairing `gclid` with the last-touch UTMs
- replay the round trip locally with `tools/qa/e2e/` (see its README)

## 7. Historical failures remain visible after server-side is disabled

Symptoms:

- Diagnostics still shows delivery failures while transport is currently off

Explanation:

- failure telemetry is retained for a period of time and represents historical operational data

Typical action:

- confirm no new failures are being added
- purge local diagnostics if you want a clean slate

## 8. HubSpot webhooks fail with `401`

Symptoms:

- the HubSpot app's webhook log shows `401` (`webhook_signature_invalid`, `webhook_timestamp_invalid` or
  `webhook_secret_missing`) and each event is retried

Explanation:

- HubSpot re-sends any `4xx`/`5xx` up to 10 times over 24 hours, so one misconfiguration produces 10 failed
  deliveries per event. ClickTrail keeps `401` for authentication failures rather than acknowledging them
- with `X-HubSpot-Signature-v3` present, ClickTrail checks the signature against `https://` + the `Host` header +
  the raw request path and query, and against the same path on the `home_url()` host, so a proxy that only rewrites
  `Host` still verifies. A proxy or CDN that strips a path prefix, rewrites the path or reorders query parameters
  breaks the signature, and v3 never falls back to v1. `X-Forwarded-*` headers are not read
- `webhook_timestamp_invalid` means `X-HubSpot-Request-Timestamp` is outside the replay window (default 300 s)

Typical fixes:

- paste the HubSpot app's client secret (not an access token) as the HubSpot provider secret
- configure the HubSpot target URL as the exact public HTTPS URL on the `home_url()` host, and have the proxy forward
  the path and query unchanged
- if the proxy must rewrite the path, add the public target URL configured in HubSpot through the
  `clicutcl_hubspot_v3_request_uris` filter (see `HOOKS-REFERENCE.md`)
- check the server clock (NTP) when timestamps are rejected
- non-conversion HubSpot events (deletion, merge, privacy deletion, unlisted types) return `200` with `ignored`;
  those are not failures

## 9. Safari visitors lose attribution after a week (cookie re-issue)

Symptoms:

- leads from Safari or iOS carry no `ct_*` values when the visitor converts days after the first visit, while Chrome visitors keep theirs

Explanation:

- Safari ITP caps cookies written by JavaScript (24 hours after a link-decorated landing, deletion after 7 days without interaction) and purges `localStorage` on the same 7-day rule. ClickTrail restores a missing cookie from the `localStorage` mirror when the mirror survived, and, with **Re-issue the attribution cookie from the server** on (`attribution_cookie_reissue`), sets the same cookie again in the response of `POST /clicutcl/v2/cookie-refresh`, which Safari does not cap
- the setting is on for fresh installs and off for upgraded ones until an admin switches it on

Typical checks:

- Site Health shows "Attribution cookie server re-issue: on/off"
- in the browser network tab, a request to `/wp-json/clicutcl/v2/cookie-refresh` follows the first page view that wrote the cookie and answers 200 with one `Set-Cookie: attribution=...; Max-Age=...`. 401 means the page was cached longer than the client token lives (7 days by default); 403 `consent_required` means the consent cookie is not readable by the server (for example a CMP that keeps consent only in `localStorage`); 403 `cookie_reissue_disabled` means the setting is off
- exclude `/wp-json/clicutcl/v2/*` from page caches, CDN rules and WAF blocks that apply to `POST` requests; the browser retries an unanswered re-issue at most once an hour. If the REST host differs from the page origin (for example `www` versus the apex), the browser skips the request because the cookie would not be sent
- the rate limiter (60 requests a minute per IP, scope `cookie_reissue`) uses the object cache when a persistent one exists and a transient otherwise, so on hosts without a persistent object cache it is best effort
- page responses never carry this cookie; if a `Set-Cookie: attribution` appears on a page GET, another plugin or the server writes it

## Attribution Readiness

Diagnostics attribution readiness calls:

- admin AJAX `clicutcl_attribution_readiness`

Use it with a bounded test JSON payload to inspect UTM field status, recognized click-ID keys/platforms, source evidence, issues, and recommendations. Optional source aliases are request-scoped JSON mappings from recognized platforms to lowercase UTM source tokens of at most 64 characters; they are validated and never stored.

The analyzer can deterministically suggest only `utm_source` when exactly one recognized platform is present. It never invents `utm_medium` or `utm_campaign`. An observed source, unresolved source macro, or multiple platform signals suppresses automatic source suggestion. Referrer evidence remains non-deterministic.

Field output includes `selection_tier` to explain whether the selected value came from `last_touch`, the bare `direct` payload tier, `first_touch`, or no valid tier. `direct` describes key precedence only; it is not a traffic-channel claim. When safe core values exist, the endpoint may also return a copy-only test URL. The builder accepts only a query-free, fragment-free HTTP(S) site URL without userinfo or an explicit port, emits at most the three canonical core UTM keys, and rejects invalid/macro or over-bound output. The admin action uses the Clipboard API only after an explicit click; it does not navigate, rewrite links, persist the URL, or change attribution state.

The response does not include click-ID values and does not prove provider delivery, production runtime behavior, or compliance. An isolated WordPress 6.8.2 / PHP 8.3 / Chrome fixture verified the local admin and browser/PHP M4 contract on 2026-08-23; release and public runtime claims remain separately gated.

## Form-readiness contract

The M5 first slice is a pure comparator and fixture corpus, not an admin tool.
It accepts only field-presence snapshots for `cf7`, `everest`, `fluent`, `formidable`,
`forminator`, `gravity`, `wpforms`, `elementor`, `ninja`, and `sureforms`. It reports expected/submitted presence and
keeps provider record, hook payload, and ClickTrail event evidence separate.

Operational limits:

- no live form definitions, entries, submissions, or provider stores are read
- no form hook, AJAX endpoint, option, table, transient, or correlation ID is added
- report scope `contract_only` means the comparator carries no runtime evidence; passing automated fixtures verifies only the comparator contract
- adapter status stays source-present / runtime-unverified
- pinned form-plugin versions plus hook, record-readback, consent, cache, AJAX,
  and browser staging are required before runtime promotion

## Endpoint Test

Diagnostics endpoint test calls:

- admin AJAX `clicutcl_test_endpoint`

Internal path:

- `Dispatcher::health_check()`

Use it to validate:

- endpoint reachability
- adapter-level health behavior

## Conflict Scan

Diagnostics conflict scan calls:

- admin AJAX `clicutcl_conflict_scan`

It is designed for deterministic local checks such as:

- cache or optimization plugins detected while client fallback is off
- FlyingPress active (warning: add the Delay JavaScript exclusion keywords `clicutcl` and `clicktrail-consent-mode`)
- active call tracking scripts detected (informational only; ClickTrail already skips `tel:` link decoration automatically)
- Woo storefront events enabled without WooCommerce
- sGTM mode enabled without a container or loader source
- sGTM mode enabled while Delivery is not using the sGTM adapter
- adapter and destination toggle mismatches
- GTM plus native destination ownership overlap
- delivery enabled without an endpoint URL

When the scan itself fails, the status line names the cause instead of only "Conflict scan failed." (#248):

| Message starts with | Meaning | What to do |
|---|---|---|
| `HTTP 403: the security check failed` | admin-ajax answered `-1`: the page's nonce expired or the session ended | Reload Diagnostics and run the scan again |
| `HTTP 403 (forbidden)` | The user lacks `manage_options` | Run it as an administrator |
| `HTTP 400: WordPress did not run the scan (response 0)` | admin-ajax answered `0`: no handler ran for the action, usually a lost login | Log in again and reload |
| `HTTP 500 (conflict_scan_failed)` | A PHP error was thrown inside the scan; the message names it with file and line | The same text is kept as Diagnostics' Last Error (`conflict_scan_failed`) after a reload, for support |
| `HTTP <status>: the server sent an unexpected response` | Not JSON: a fatal error page, a WAF or a security plugin block. The first 160 characters follow, without markup | Check the PHP error log and any firewall rule on `admin-ajax.php` |
| `admin-ajax.php could not be reached` | The request never got a response (network, blocked URL, browser extension) | Retry; check firewall and security plugins |
| `No response after 90 seconds` | The browser stopped waiting | The server may still be running the scan; check PHP time limits and proxy timeouts |

A fatal error PHP cannot catch (out of memory, time limit) arrives as the unexpected-response row and is not stored as Last Error.

## Backup and Restore

Diagnostics backup actions call:

- admin AJAX `clicutcl_export_settings_backup`
- admin AJAX `clicutcl_import_settings_backup`

They cover the five main option stores:

- `clicutcl_attribution_settings`
- `clicutcl_consent_mode`
- `clicutcl_gtm`
- `clicutcl_server_side`
- `clicutcl_tracking_v2`

Restore runs through the same sanitizers used by the live admin save flow instead of raw option writes.

## Woo Order Trace Lookup

Diagnostics Woo lookup calls:

- admin AJAX `clicutcl_lookup_woo_order_trace`

Source paths are present for inspecting:

- stored purchase trace snapshots
- stored `order_paid`, `order_refunded`, and `order_cancelled` milestone traces
- queue retry status for matching event IDs

This lookup remains runtime-unverified and can expose identity-bearing trace
content to authorized administrators. Do not treat its structural smoke check as
privacy-lifecycle or HPOS proof.

## Woo conversion-readiness contract

M6-A adds a pure source contract, not an operational endpoint. Sixteen synthetic
scenarios cover granted/denied consent, reload markers, paid transitions,
partial/full refunds, currency/value edges, dedup, classic/HPOS, trace privacy,
invalid input, and queued replay after withdrawal.

The report scope is always `contract_only`. No real order should be supplied to
it. M6-B staging must use isolated synthetic orders and allowlisted evidence;
it must not emit customer data, raw order/refund IDs, IP/user-agent values, or
provider payloads.

## Debug Windows

Diagnostics can enable a short debug window through:

- `clicutcl_debug_until`

Use debug temporarily when investigating:

- event intake behavior
- dispatch failures
- queue retry issues

## Cleanup

Daily cleanup removes:

- old event log rows from `clicutcl_events`
- old queue rows from `clicutcl_queue`
- expired WhatsApp reference rows from `clicutcl_whatsapp_refs`
- old touch event rows from `clicutcl_touch_events`
- expired ClickTrail metadata from WooCommerce orders, Easy Digital Downloads orders and registered users

A missing table skips only its own step. The other steps still run.

Retention defaults:

- events: attribution retention days
- queue: 7 days, filterable; pending rows deleted at this age never reached the collector and are counted (`queue_expired_pending` telemetry, action `clicutcl_queue_pending_expired`); dead-letter rows keep 30 days
- WhatsApp reference codes: attribution retention days (each row carries its own `expires_at`)

## Multisite

Touch-event schema version 4 preserves historical rows and adds logical-event deduplication.
Verify `clicutcl_db_version = 7`, `clicutcl_touch_events_table_ready = 1`, `clicutcl_touch_events_provenance_ready = 1` and `clicutcl_whatsapp_refs_table_ready = 1` after an upgrade (schema 5 adds `clicutcl_whatsapp_refs`; it is recorded only when that table exists; schema 6 adds the touch-events `intake`, `integration` and `landing_path` columns and the `blog_event_created` index, and the table is reported ready only when those columns exist; schema 7 adds the four interaction / conversion-origin columns to `clicutcl_touch_events`).

The upgrade on any existing install, including a site coming from 1.15.0 or 1.16.0 at schema 5, runs on the first `wp-admin` screen load by a logged-in administrator (`manage_options`), cron run or WP-CLI command after the update, never on a visitor request (front end, REST, `admin-ajax.php`, `admin-post.php` or a `wp-admin` URL requested while logged out). Back up the database before updating a site with a large touch-events table, and run the upgrade from WP-CLI there (any `wp` command that loads the plugin triggers it); the 5-to-7 `ALTER TABLE` took 0.93 s on 300,000 touch rows (MariaDB 10.11, release review) and has not been measured on MySQL 5.7 or larger tables. Until it finishes, a site at schema 5 records conversions with the 1.x column set and the Conversions screen stays unavailable. If the version stays at 6 with `clicutcl_touch_events_provenance_ready = 0`, the columns could not be added: conversions are still recorded and listed, the four values are not stored (those rows read `unknown` later, with no backfill), and the attempt repeats at most hourly in those contexts.

### Conversions screen shows nothing

`ClickTrail > Conversions` reads `wp_clicutcl_touch_events`. Check, in order: the schema is 6 or higher and the table is ready (Diagnostics); attribution capture is on; a supported form plugin, WooCommerce or EDD is active; the test visit carried campaign parameters (form submissions without attribution are not dispatched, so they are never listed); marketing consent was granted when consent mode requires it; the row is not older than the retention period. Browser-route events (`lead`, `sign_up`, `book_appointment` from `/events/batch`) are stored with `intake=browser` and are intentionally not listed. A 50 000-row CSV export took about 6 s locally on 100 000 rows; slow hosts with a 30 s PHP limit should filter by date before exporting.
Incomplete migrations suppress new touch-ledger writes while leaving transport independent;
inspect database migration errors before using reporting totals. Existing historical duplicates
are not deleted or inferred. The disposable migration check lives at
`tools/qa/touch-events-db.test.php` and must never run against an existing ClickTrail database.

When multisite network defaults are configured:

- server-side transport can inherit network settings
- site-level `use_network` controls whether the site overrides them

## Uninstall

Default uninstall behavior:

- remove options (`Installer::UNINSTALL_OPTION_NAMES`, including the queue lock row)
- clear transients
- clear scheduled hooks
- drop plugin tables

On multisite, uninstall repeats all four steps on every site of the network and then deletes the
network option `clicutcl_server_side_network`.

Uninstall also removes ClickTrail metadata from WooCommerce orders, Easy Digital Downloads orders and users,
once, from the site that ran it. `clicutcl_uninstall_order_meta_incomplete` and
`clicutcl_uninstall_user_meta_incomplete` fire when some of it could not be deleted.

Preservation override:

- `clicutcl_preserve_data_on_uninstall`
