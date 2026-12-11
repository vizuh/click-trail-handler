# Plugin Overview

- **Audience**: contributors, maintainers, and reviewers
- **Canonical for**: runtime scope, bootstrap flow, subsystem ownership, and active vs compatibility paths
- **Update when**: boot flow, module boundaries, or major runtime responsibilities change
- **Last verified against version**: `1.8.5`

## Product Summary

ClickTrail is a WordPress attribution and tracking plugin focused on preserving conversion context and making it usable across forms, WooCommerce, browser events, and optional server-side delivery.

The plugin is designed to solve practical attribution failures:

- source loss across multi-page and multi-session journeys
- cached pages stripping hidden-field behavior
- AJAX-rendered or dynamic forms missing attribution values
- cross-domain journeys losing continuity
- consent-aware sites needing attribution and delivery to agree

Current codebase version: `1.7.0`.

Runtime requirements:

- WordPress `6.5+`
- PHP `8.1+`

## High-Level Capability Model

The current admin and documentation model uses four capability areas:

- **Capture**: attribution collection, retention, and cross-domain continuity
- **Forms**: form enrichment, WhatsApp continuity, and external form-source intake
- **Events**: browser event collection, GTM helpers, destinations, and lifecycle updates
- **Delivery**: server-side transport, privacy, queue health, and diagnostics

The runtime still stores part of the advanced settings in `clicutcl_tracking_v2`, but that is an internal compatibility detail, not a public product concept.

## Where Teams Usually Get Value

ClickTrail is most useful when a team needs attribution to become operational, not just analytical.

Common value surfaces:

- form submissions carry source context into lead review workflows
- WooCommerce orders retain campaign context inside WordPress
- browser events push consistent signals into GTM and related analytics tooling
- server-side delivery adds retries, queueing, and diagnostics when a downstream endpoint exists
- selective native destinations can expand without bypassing the canonical delivery model

The plugin is intentionally layered so teams can adopt it progressively:

1. preserve attribution
2. expose it in forms or WooCommerce
3. add browser events if needed
4. add server-side delivery when the operational endpoint is ready

See [../guides/IMPLEMENTATION-PLAYBOOK.md](../guides/IMPLEMENTATION-PLAYBOOK.md) for the practical rollout patterns behind that sequence.

## Bootstrap and Lifecycle

Main entry point: `clicutcl.php`

Bootstrap sequence:

1. Define plugin constants and compatibility helpers.
2. Load Composer autoloader when present.
3. Load the plugin autoloader plus bootstrap fallbacks.
4. Call `CLICUTCL\Services\Surfaces::boot()` (behind `class_exists()`), right after `Option_Cache::register_hooks()`. This is the seam for the agent and CLI surfaces (spec 040): it calls `register()` on `CLICUTCL\Abilities\Registrar` and `CLICUTCL\CLI\Commands` when those classes exist. It runs at plugin load rather than in `Core::run()` because the plugin boots on `init` priority 20 and the Abilities API init hooks may fire earlier. A surface whose `register()` throws is recorded (redacted) in `Surfaces::failures()` and does not stop the other. See "Agent and automation surfaces" below.
5. Register activation and deactivation hooks.
6. Hook `clicutcl_init()` into WordPress `init`.
7. Instantiate `CLICUTCL\Plugin` during `init` after preflight checks.
8. Run admin and public hooks.

Activation:

- creates or updates `clicutcl_events` and `clicutcl_queue`
- writes DB readiness flags
- seeds `clicutcl_tracking_v2` defaults when missing
- schedules daily cleanup
- ensures the queue cron exists

Deactivation:

- clears cleanup cron
- clears queue cron

## Major Runtime Components

## 1. Core bootstrap

`includes/class-clicutcl-core.php`

Responsibilities:

- boot admin surfaces
- register public scripts conditionally
- register REST routes
- initialize consent, GTM, cleanup, queue, form integrations, and WooCommerce integration

## 2. Frontend attribution

`assets/js/clicutcl-attribution.js`

Responsibilities:

- capture UTMs, click IDs, and referrers, including organic/social/referral fallback when tagged campaign signals are absent
- persist attribution in first-party client storage
- populate supported form fields
- decorate approved cross-domain links
- handle WhatsApp attribution append behavior
- mint and use attribution-token helper endpoints when enabled

## 3. Browser events

`assets/js/clicutcl-events.js`

Responsibilities:

- push events to `window.dataLayer`
- collect search, file download, scroll, engagement, lead-gen, and one-time WordPress auth/comment signals
- emit WooCommerce storefront events such as `view_item`, `view_item_list`, `add_to_cart`, `remove_from_cart`, and `begin_checkout` when enabled
- build canonical payloads for REST intake
- send batch events only when event transport is available

## 4. Consent and GTM helpers

`includes/Modules/consent-mode/`
`includes/Modules/GTM/`
`assets/js/clicutcl-consent-bridge.js`
`assets/js/clicutcl-consent.js`

Responsibilities:

- determine whether consent is required
- bridge consent state into runtime behavior
- optionally render the plugin consent banner
- optionally inject a GTM container snippet

## 5. Canonical tracking pipeline

`includes/tracking/`

Responsibilities:

- client token minting and verification
- canonical event schema
- consent-aware identity resolution
- webhook auth
- dedup storage
- masked admin-safe settings access

## 6. REST intake

`includes/api/class-tracking-controller.php`

Active routes:

- `POST /clicutcl/v2/events/batch`
- `POST /clicutcl/v2/attribution-token/sign`
- `POST /clicutcl/v2/attribution-token/verify`
- `POST /clicutcl/v2/webhooks/{provider}`
- `POST /clicutcl/v2/lifecycle/update`
- `GET /clicutcl/v2/diagnostics/delivery`
- `GET /clicutcl/v2/diagnostics/dedup`

## 7. Server-side delivery

`includes/server-side/`

Responsibilities:

- adapter selection
- delivery dispatch
- queue retries with backoff
- endpoint health checks
- failure telemetry
- delivery diagnostics ring buffers
- registry-backed adapter metadata for admin and diagnostics alignment

## 8. WordPress integrations

`includes/integrations/`

Responsibilities:

- supported form adapters
- WooCommerce order attribution
- WooCommerce purchase event pushes
- WooCommerce order-status milestones
- optional purchase and milestone dispatch into the delivery pipeline

## 9. Pure evidence analyzers

`includes/Intelligence/`

Responsibilities:

- analyze bounded UTM/click-ID evidence without persistence or delivery
- build a copy-only test URL from allowlisted UTM fields
- compare versioned form field-presence snapshots across submitted, provider-record, hook-payload, and ClickTrail-event surfaces
- classify synthetic Woo source/consent/event/dedup/queue/value/refund/HPOS/privacy evidence across 16 scenarios

All three pure analyzers use `evidence_scope: contract_only`. They have no live form or order reader, admin endpoint, persistence, provider call, or runtime-verification claim.

## 10. Agent and automation surfaces

Three read-only surfaces share one operations catalog (`CLICUTCL\Services\Operations`, eleven operations: ten from `Core_Operations`, `plan-repair` from `Repair_Operations`):

- the application services themselves, called in process by the doctor, Site Health and the repair planner ([APPLICATION-SERVICES.md](../reference/APPLICATION-SERVICES.md));
- `wp clicktrail` commands, registered by `CLICUTCL\CLI\Commands` only when WP-CLI is loaded ([WP-CLI.md](../reference/WP-CLI.md));
- abilities, registered by `CLICUTCL\Abilities\Registrar` with the WordPress Abilities API ([ABILITIES.md](../reference/ABILITIES.md)).

Both registering surfaces are started by `Surfaces::boot()` at file load, before `init` (bootstrap step 4). Each detects its runtime: the registrar adds no hook when `wp_register_ability()` or `wp_register_ability_category()` is missing (WordPress before 6.9), and the command class returns when `WP_CLI` is not loaded. The abilities are registered only when `clicutcl_tracking_v2.feature_flags.abilities_enabled` is `1` (default `0`, set in ClickTrail > Settings > Delivery > "Automation & agent access"); the flag is read when the abilities registry initialises. Every operation needs `manage_options` and goes through `Operations::run()`, which checks access, validates and clamps input. Nothing on these surfaces writes.

## Admin Surfaces

Main admin class: `includes/admin/class-admin.php`

Primary screens:

- `ClickTrail > Settings`
- `ClickTrail > Logs`
- `ClickTrail > Diagnostics`

Multisite only:

- `ClickTrail Network`

The current settings screen is a unified JavaScript app rendered inside `wp-admin` and loaded from `assets/js/admin-settings-app.js`.

The admin surface now also includes:

- a read-only setup checklist in Settings
- Diagnostics conflict scanning
- Attribution Readiness test-payload analysis and copy-only URL guidance
- settings backup and restore
- Diagnostics Woo order trace lookup
- a Conversions screen (`page=clicutcl-conversions`) listing trusted conversions from `wp_clicutcl_touch_events`, with filters and CSV export (booted from `clicutcl.php` with `Conversions_Page::init()`)
- a one-time WordPress.org review request after the first trusted attributed conversion (`Review_Request::init()`, ClickTrail screens only)

## Active vs Legacy

Active:

- unified settings app
- v2 REST controller
- current server-side queue and diagnostics flow

Legacy or compatibility-only:

- internal `clicutcl_tracking_v2` option name
- some older admin assets still present in the repository but not used by the active settings screen

The legacy v1 log controller is no longer present; `clicutcl/v2` is the only registered REST namespace.

## Recommended Reading Order

If you are trying to understand the plugin end-to-end:

1. this document
2. [EVENT-PIPELINE.md](EVENT-PIPELINE.md)
3. [DATA-MODEL.md](DATA-MODEL.md)
4. [../guides/IMPLEMENTATION-PLAYBOOK.md](../guides/IMPLEMENTATION-PLAYBOOK.md)
5. [../reference/INTEGRATIONS.md](../reference/INTEGRATIONS.md)
