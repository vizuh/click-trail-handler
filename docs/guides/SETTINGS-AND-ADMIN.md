# Settings and Admin Reference

- **Audience**: contributors, maintainers, designers, and reviewers
- **Canonical for**: admin IA, screen structure, option mapping, and settings save behavior
- **Update when**: tabs, settings grouping, screen slugs, or admin save contracts change
- **Last verified against version**: `1.8.5`

This document describes the active admin experience and how it maps back to the stored option keys.

## Menu Structure

Defined in `includes/admin/class-admin.php`.

Top-level menu:

- `ClickTrail` -> `page=clicutcl-conversions` (`Admin::menu_parent_slug()`; falls back to `page=clicutcl-settings` when the Conversions class is not loaded)

Submenus, in this order (all registered by `Admin::admin_menu()`):

- `Conversions` (`page=clicutcl-conversions`, `includes/admin/class-conversions-page.php`): what was recorded
- `Link Builder` (`page=clicutcl-link-builder`, `Admin::LINK_BUILDER_SLUG`): tag a campaign link before publishing it
- `Settings` (`page=clicutcl-settings`): what ClickTrail does
- `Diagnostics` (`page=clicutcl-diagnostics`): check that it works, look up a test or an order, back up or clear data
- `Logs` (`page=clicutcl-logs`): raw form submission records

Every screen opens with the same header: a small "ClickTrail" eyebrow, the screen name as the `h1`, and one sentence that says what the screen is for. Screen IDs follow the parent: `toplevel_page_clicutcl-conversions` for Conversions and `clicktrail_page_clicutcl-*` for the others. `admin.php?page=<slug>` links work whatever the parent is.

Multisite only:

- `ClickTrail Network`

## Current Settings IA

The main settings surface is a unified admin app mounted into `#clicutcl-admin-settings-root`.

Above the tabs, a setup overview shows one status pill per area (Capture, Forms, Events, Cross-domain, Delivery, Consent), how many checks need review, and a **Show setup checklist** button. The checklist starts open when any row needs attention and folded otherwise. Below the tabs, one sentence describes the active tab (`get_settings_app_tabs()` `description`).

The read-only setup checklist covers:

- Capture
- Consent Guidance
- Forms
- Events
- Delivery
- sGTM
- Woo

Checklist rows with a mapped target are clickable. They switch to the relevant tab and scroll to the matching section card:

- `Capture` -> `Capture` tab -> `Core tracking`
- `Consent Guidance` -> `Privacy` tab -> `Privacy & consent` (`target_tab` `privacy`, `target_section` `delivery-privacy`; the section ID kept its old name)
- `Forms` -> `Forms` tab -> `On-site form capture`
- `Events` -> `Events` tab -> `Event collection`
- `Delivery` -> `Delivery` tab -> `Server-side transport`
- `sGTM` -> `Events` tab -> `sGTM setup wizard`
- `Woo` -> `Events` tab -> `WooCommerce`

Tab order:

1. `Capture`
2. `Forms`
3. `Events`
4. `Privacy`
5. `Delivery`

Operational screens stay separate:

- `Conversions`
- `Link Builder`
- `Diagnostics`
- `Logs`

The settings screen requires JavaScript in `wp-admin`.

## Tab Responsibilities

## Capture

Purpose:

- enable attribution
- configure retention
- manage cross-domain continuity

Primary user-facing controls:

- attribution enablement
- attribution retention
- cookie scope (`cookie_scope`: host only, registrable domain, custom parent domain) and custom cookie domain (`cookie_custom_domain`); registrable shares cookies with every subdomain of the site, including staging, so pick host only when subdomains must stay separate; a custom domain that is not a parent of the site host or is a public suffix is saved as host only with a settings error
- attribution cookie server re-issue (`attribution_cookie_reissue`, **Re-issue the attribution cookie from the server**): after the script writes the attribution cookie, one `POST /clicutcl/v2/cookie-refresh` makes the server set the same cookie again, which Safari ITP does not cap. Off for existing installs, seeded on for fresh installs; needs a REST `POST` that caches and firewalls leave alone
- link decoration
- allowed domains
- skip signed URLs
- pass cross-domain token
- embedded widget hosts (exact hosts for `window.ClickTrail.decorateEmbedUrl()`)
- GA4 measurement ID (`ga4_measurement_id`): pins which `_ga_<property>` cookie supplies the GA4 session ID when several GA4 properties share the domain; empty reads the first `_ga_*` cookie with a session ID (source-present / runtime-unverified, #135)

## Link Builder

Screen `page=clicutcl-link-builder` (#261, not a setting). The settings app script mounts it into `#clicutcl-link-builder-root` with a minimal config (`view` `link-builder`, the AJAX URL and the settings nonce). Until the 2.0.0 admin reorganization it was a card at the bottom of the Capture tab.

Layout: a **Campaign details** card (landing page, then source, medium and campaign, then term and content, each with a one-line hint) and a **Your link** card beside it that shows the channel, the tagged link and the notes. Enter in any field builds the link.

Enter a landing page URL, source, medium, campaign and optional term and content, then **Build link**. Values are trimmed, lower-cased, capped at 255 bytes and RFC 3986 encoded (spaces become `%20`; `{` and `}` stay literal so ValueTrack and Meta macros still work). Existing query parameters are kept, an existing `utm_*` parameter is replaced, and the UTM parameters go before any `#fragment`. Non-HTTP schemes, credentials in the URL and control characters are rejected; an empty source or medium is named and no link is offered. The card then shows the channel the server classifier (`Gf_Channel_Resolver::resolve()`, no referrer) gives a click on that link, warns when it is `Unknown`, and adds a softer note when the medium contains `paid`, `cpc`, `ppc` or `cpm` but the result is not an ads label. It also notes a macro and a landing page on another host. The output is a read-only field with an explicit **Copy link** button. Nothing is stored, logged, counted or sent off the site, and the fields are empty after a reload. Logic in `CLICUTCL\Admin\Utm_Link_Builder`, AJAX action `clicutcl_build_utm_link`.

## Forms

Purpose:

- keep attribution attached to forms and lead-entry surfaces

Primary controls:

- client-side capture fallback
- dynamic-content watching
- overwrite behavior
- form field setup (one-click `ct_*` fields, #247)
- WhatsApp tracking
- external form source webhooks
- advanced observer selector

Form field setup (card `forms-field-setup`) lists the published forms of Gravity Forms, WPForms, Formidable Forms and Forminator, grouped by builder, as Connected, Partly connected (with the missing names) or Not connected. The state is read from each form's fields on every load; ClickTrail stores no list of connected forms. **Connect** acts on one form only (there is no "connect all" and nothing connects on activation or form creation): it re-reads the form and adds a hidden field for each key of the standard set (`Form_Field_Connector::STANDARD_KEYS`: `ct_ft_source`, `ct_ft_medium`, `ct_ft_campaign`, `ct_ft_channel`, `ct_lt_source`, `ct_lt_medium`, `ct_lt_campaign`, `ct_lt_channel`, `ct_gclid`, `ct_fbclid`, `ct_msclkid`) the form does not already carry. "Already carries" is the adapter's own marker rule (`marked_keys()` on each adapter), so a field added by hand under any accepted marker counts and a label such as `ct_gclid note` does not. A second Connect adds nothing ("Already connected"). The new fields carry no value; the adapters fill them at submit. The result tells the operator to reload an open form editor (a save from a stale editor can drop the new fields), lists keys not added when the builder refused one, and, for Gravity Forms, says when the form's Attribution Tracking switch is off. On WPForms Lite Connect adds nothing and shows the manual steps, because the Hidden field is Pro-only and never renders in Lite. Diagnostics' Conflict Scan links each "has no ct_* attribution fields" finding to the form editor and to this card (`tab=forms#forms-field-setup`). Builder details: `docs/reference/INTEGRATIONS.md`.

## Events

Purpose:

- configure browser event collection, WooCommerce event behavior, and the unified event pipeline

Primary controls:

- browser event collection
- GTM container ID
- GTM loader mode
- tagging server URL
- first-party script delivery
- custom loader path
- sGTM setup wizard with preview checks and destination template hints
- WooCommerce storefront events
- richer Woo `dataLayer` contract and optional consent-aware `user_data`
- Conversion semantics: **Purchase counts when** (`purchase_trigger`) and **Thank-you page counts as a lead** (`thank_you_lead`), stored in `clicutcl_attribution_settings` and sent as `capture.purchase_trigger` / `capture.thank_you_lead` in the unified payload, with the double-counting warning
- registry-driven destination toggles
- destination enablement
- lifecycle update intake

WooCommerce guidance now lives inside the `Events` tab rather than in a separate Woo settings screen. That card explains:

- where WooCommerce order attribution is stored
- that the `Source` column and `Marketing Attribution` order panel support classic and HPOS order screens

The orders list `Source` column shows the first-touch channel label (`Google Ads`, `Microsoft Ads`, `ChatGPT`, ...), from
`Gf_Channel_Resolver` run on one touch only: the first touch when it has any value, else the latest touch as a whole, else
the top-level click IDs. Touches are never mixed. With no classifiable signal it falls back to `source / medium`, then
`Direct`. The `Marketing Attribution` panel lists every first-touch click ID from `Attribution_Provider::get_click_id_fields()`
plus `gad_source`, `gad_campaignid` and `oppref`.
- how purchase pushes work in the browser and the server pipeline (when they count is the Conversion semantics card)
- what the optional storefront events setting does, including `view_item`, `view_item_list`, `view_cart`, `add_to_cart`, `remove_from_cart`, and `begin_checkout`
- what the richer Woo `dataLayer` contract adds for GTM-first setups
- where to verify Woo attribution and event output

## Privacy

Purpose:

- decide whether ClickTrail waits for consent before it stores campaign data, and which consent signal it reads

Primary controls (card `sectionId` `delivery-privacy`, title "Privacy & consent"; it was on the Delivery tab before 2.0.0):

- consent mode on or off
- consent behavior (strict, relaxed, region-based)
- regions requiring consent
- consent source and wait time

## Delivery

Purpose:

- manage server-side transport and operational safeguards

Primary controls:

- server-side transport
- registry-driven adapter selection
- timeout and failure telemetry
- advanced delivery and security settings
- delivery health summary with links to Logs and Diagnostics
- `Automation & agent access` (see below)

### Automation & agent access card

- Card `sectionId` `delivery-agents`, title "Automation & agent access", on the Delivery tab after the delivery health summary and before "Advanced delivery controls". It is not collapsible and starts open.
- One control: "Allow remote read-only access through the WordPress Abilities API", settings field `delivery.agents.abilities_enabled`, stored as `clicutcl_tracking_v2.feature_flags.abilities_enabled` (`0` or `1`, default `0` on install and on upgrade). Saved through `wp_ajax_clicutcl_save_admin_settings` like every other field (capability `manage_options`, nonce `clicutcl_admin_settings`); a save that does not send the field keeps the stored value.
- Needs WordPress 6.9 or later. The app receives `config.environment.abilities_api` from `Registrar::available()`, which is true only when the registrar found the whole Abilities API at plugin load and attached its hooks (an API supplied later, by a plugin that loads after ClickTrail, or only in part counts as unavailable). On older WordPress the toggle is disabled and its help says that WordPress 6.9 is required and that the WP-CLI commands work on this site.
- The card text says what turning it on opens: any logged-in user can see that the operations exist, only administrators can run them (every Application Password of every administrator included), other plugins using the Abilities API can offer them to their own clients, data returned to an agent leaves the site, and order numbers (`include_order_id`) should not be requested by third-party agents. It links to the GitHub copy of [ABILITIES.md](../reference/ABILITIES.md), because `docs/` is not in the plugin zip.
- WP-CLI (`wp clicktrail ...`) needs no setting and works whether the switch is on or off.
- Lifecycle: the flag survives deactivation, a full uninstall deletes `clicutcl_tracking_v2`, and an uninstall with `clicutcl_preserve_data_on_uninstall` returning true sets the flag back to `0` and changes nothing else in the option (no write when it is already off). A settings backup import keeps the site's current value of the flag: the card is the only place that turns it on (`AbilitiesExposureToggleTest`).
- Tests: `tests/unit/AbilitiesExposureToggleTest.php`, `tests/unit/UninstallAbilitiesFlagTest.php`, `tools/qa/abilities-exposure-toggle.test.js` (in `npm run test:admin`).

Card ids (`sectionId`) and control labels are referenced by repair plans ([REPAIR-PLANS.md](../reference/REPAIR-PLANS.md) "Admin locations"); renaming a card or a label means updating the repair rules and that table.

## Legacy URL Compatibility

The active tab resolver preserves older URLs and maps them forward:

- `general`, `attribution` -> `capture`
- `whatsapp`, `channels` -> `forms`
- `gtm`, `integrations`, `tracking`, `trackingv2`, `advanced` -> `events`
- `server`, `server-side`, `destinations` -> `delivery`
- `consent` -> `privacy` (before 2.0.0, `consent` and `privacy` both opened `delivery`)

When `tab=trackingv2` is used, the app routes to `Events` and shows a migration notice.

## Admin Assets

Primary settings assets:

- `assets/js/admin-settings-app.js`
- `assets/css/admin.css`
- `assets/css/admin-refresh.css`: visual layer for Settings, Link Builder, Conversions, Logs, Diagnostics, and the setup wizard (loaded after
  `wizard.css` there). Compiled by Tailwind from `tools/admin-css/admin-refresh.src.css`; do not edit the output by hand.
  - Rebuild: `npm install && npm run build:admin-css`, then commit the compiled file.
  - Rules use `@apply` only and are nested under `.clicktrail-settings-wrap`, `.clicktrail-diagnostics-wrap`,
    `.clicktrail-logs-wrap`, and `.clicutcl-wizard-wrap`, so nothing leaks into the rest of wp-admin. CI runs `tools/admin-css/check-scope.js`
    to enforce this.
  - Styling targets existing class names only; markup and behavior are unchanged.
  - Font: Urbanist (SIL OFL 1.1), bundled at `assets/fonts/urbanist-latin-var.woff2` with `assets/fonts/OFL.txt`;
    no remote font requests.

Other admin assets:

- `assets/js/admin-diagnostics.js`
- `assets/js/admin-sitehealth.js`

## Option Stores

The current UI is capability-based, but persistence still fans out into the existing option keys.

## `clicutcl_attribution_settings`

Used by:

- Capture
- parts of Forms

Relevant keys:

- `enable_attribution`
- `cookie_days`
- `enable_js_injection`
- `inject_mutation_observer`
- `inject_overwrite`
- `inject_observer_target`
- `enable_link_decoration`
- `link_allowed_domains`
- `link_skip_signed`
- `enable_cross_domain_token`
- `embed_allowed_domains`
- `ga4_measurement_id` (default empty): one or more GA4 measurement IDs (`G-` plus letters and digits, comma separated, uppercased on save, anything else dropped; the setup wizard writes the same key). Localized as `clicutcl_config.ga4MeasurementId` and pins the `_ga_<ID>` cookie that supplies `ga_session_id` / `ga_session_number`
- `enable_whatsapp`
- `purchase_trigger` (`thankyou` | `paid`; schema default and missing key `thankyou`, fresh installs seeded `paid`): when a WooCommerce or Easy Digital Downloads `purchase` counts. `paid` reports it when the order reaches a paid status (server copy from the paid hooks, browser copy on the thank-you page only for a paid order); see [INTEGRATIONS.md](../reference/INTEGRATIONS.md#conversion-semantics-purchase_trigger-spec-014). Never written by upgrades or the setup wizard
- `thank_you_lead` (`always` | `fallback` | `never`; schema default and missing key `always`, fresh installs seeded `never`): whether a page matched by `clicutcl_thank_you_matchers` also pushes the legacy `lead` after its `ct_thank_you_view` step. Localized as `clicutclEventsConfig.thankYouLead`
- `whatsapp_append_attribution` (default off): the pre-filled WhatsApp text gets a short `Ref: CT-<8 chars>` code that the server maps to the stored attribution; Diagnostics > WhatsApp Reference Lookup resolves it. The click event `contact_whatsapp_start` does not depend on this setting

Sanitizer:

- `Admin::sanitize_settings()`

## `clicutcl_consent_mode`

Used by:

- Privacy -> Privacy & consent

Managed by:

- `CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings`

Key fields:

- `enabled`
- `mode`
- `regions`
- `cmp_source`
- `cmp_timeout_ms`
- `cookie_name`
- `gcm_analytics_key`

## `clicutcl_gtm`

Used by:

- Events -> GTM and Woo `dataLayer`

Key fields:

- `container_id`
- `mode`
- `tagging_server_url`
- `first_party_script`
- `custom_loader_enabled`
- `custom_loader_url`
- `woo_enhanced_datalayer`
- `woo_include_user_data`

## `clicutcl_server_side`

Used by:

- Delivery -> Server-side transport

Key fields:

- `enabled`
- `endpoint_url`
- `adapter`
- `timeout`
- `use_network`
- `remote_failure_telemetry`

Multisite network key:

- `clicutcl_server_side_network`

## `clicutcl_tracking_v2`

Used internally by:

- advanced event and delivery settings
- WooCommerce storefront events flag
- destination enablement
- external provider secrets
- lifecycle endpoint switch and token (`lifecycle.crm_ingestion.enabled`, default 0, and `lifecycle.crm_ingestion.token`); with the switch off, `lifecycle/update` refuses token callers with 403 `lifecycle_disabled`
- dedup, security, and diagnostics tuning

This option remains active for backward compatibility even though "Tracking v2" is no longer user-facing.

Relevant feature flags now include:

- `event_v2`
- `woocommerce_storefront_events`
- `external_webhooks`
- `connector_native`
- `diagnostics_v2`
- `lifecycle_ingestion`
- `abilities_enabled` (default 0; admin field `delivery.agents.abilities_enabled`, Delivery tab > Automation & agent access): registers the read-only `clicktrail/*` abilities on WordPress 6.9 and later; see [ABILITIES.md](../reference/ABILITIES.md)

Relevant destination keys now include:

- `meta`
- `google`
- `linkedin`
- `reddit`
- `pinterest`
- `tiktok`

Form capture and form-event identity keys:

- `form_capture`: one switch per form platform, keyed by the slug written to `clicutcl_events` (`contact-form-7`, `elementor_forms`, `everestforms`, `fluentform`, `formidable`, `forminator`, `gravityforms`, `jetformbuilder`, `kadence_forms`, `metform`, `ninjaforms`, `sureforms`, `wpforms`). Default `1`. `0` registers no submission hooks for that platform, so its submissions are not logged, deduplicated or dispatched, and Elementor's `ct_*` hidden-field fill stops too. The browser scripts also send nothing for that platform: the Contact Form 7 `lead` and `lead_submit`, and the `form_start` and `form_submit_attempt` events for a form it recognizes as that plugin's by the plugin's own markup (every platform listed here; see [INTEGRATIONS.md](../reference/INTEGRATIONS.md#forms)).
- `identity_policy.form_submission_identity`: `hashed` (default) keeps the hashed email and phone on form-submission events; `none` stores and dispatches no identity for form submissions. Unknown values fall back to `hashed`.

There is no admin control for `form_capture` and `identity_policy` in this release; set them in the `clicutcl_tracking_v2` option.

## Unified Settings AJAX

The active settings screen uses these admin AJAX actions:

- `wp_ajax_clicutcl_get_admin_settings`
- `wp_ajax_clicutcl_save_admin_settings`
- `wp_ajax_clicutcl_sgtm_preview_check`
- `wp_ajax_clicutcl_list_form_connections` (Forms > Form field setup: forms and their `ct_*` state; read-only)
- `wp_ajax_clicutcl_connect_form_fields` (`builder` = `gravity`, `wpforms`, `formidable` or `forminator`, `form_id`; adds the missing standard fields to that one form; HTTP 400 with the same result shape when nothing was added)
- `wp_ajax_clicutcl_build_utm_link` (Link Builder screen; `manage_options` and the settings nonce; read-only)

All require `manage_options` and the `clicutcl_admin_settings` nonce.

Implemented in:

- `includes/admin/traits/trait-admin-diagnostics-ajax.php`

The grouped payload is translated back into:

- `clicutcl_attribution_settings`
- `clicutcl_consent_mode`
- `clicutcl_gtm`
- `clicutcl_server_side`
- `clicutcl_tracking_v2`

`clicutcl_save_admin_settings` reads `settings` as a JSON string, unslashes it once and decodes it before any sanitising, so secrets and URLs reach their per-field sanitisers unchanged. The option sanitisers (`Admin::sanitize_settings()`, `Admin::sanitize_server_side_settings()`, `Tracking_Settings::sanitize()`) expect already-unslashed input and do not unslash again, so backslashes in secrets and selectors survive a save or a backup import. A missing or undecodable payload (anything that does not decode to an array) returns a JSON error with HTTP 400 and saves nothing.

A field the payload leaves out keeps its stored value, so a client may send only the fields it changes (the settings screen always sends every field). A field it sends is saved even when it is `false`, `0` or `''`; a sent `0` for a security limit is still clamped to that limit's minimum. On multisite, a payload without `delivery.server.use_network` keeps the site's choice: a site that follows the network settings keeps following them, and its own server fields are not edited, as when `use_network` is sent as `1`. The `cookie_name` and `gcm_analytics_key` keys of `clicutcl_consent_mode` have no payload field and are reset to their defaults on every save.

The admin payload also includes:

- registry-backed adapter and destination metadata
- setup checklist rows
- delivery operations summary data

The sGTM setup wizard uses:

- `wp_ajax_clicutcl_sgtm_preview_check`

That action evaluates the current unsaved Events payload, probes the configured loader and collector URLs when possible, and returns destination template hints for GTM-first rollout checks.

## Conversions Screen

Screen: `page=clicutcl-conversions`. Capability: `manage_options`.

Backed by:

- `includes/admin/class-conversions-page.php` (screen, filters, empty states, CSV handler)
- `includes/admin/class-conversions-list-table.php` (`WP_List_Table`, 20 rows per page)
- `includes/admin/class-conversions-query.php` (all SQL, status rules, CSV row building)
- `wp_clicutcl_touch_events` (schema 6)

Lists trusted conversions (`form_submission`, `purchase`, `lead`, `book_appointment`, `sign_up` with
`intake` `server` or `webhook`, plus pre-schema-6 `form_submission` / `purchase` rows): date (site
timezone), type, integration, first and last touch source / medium / campaign, landing path, and an
attribution status (`Attributed` = source plus medium or campaign; `Partially attributed`; `No campaign
data`). Missing values show a dash with "Not recorded" for screen readers; nothing is inferred as direct.

Filters (GET, read only when the `_ctnonce` nonce is valid): date from/to, integration, conversion type,
status, and a search across campaign, source, medium and landing path. Pagination uses LIMIT/OFFSET.

Export: `Export CSV` posts to `admin-post.php?action=clicutcl_export_conversions` with a nonce and the
current filters. The handler checks `manage_options` and the nonce (403 otherwise), streams UTF-8 with a
BOM, at most 50 000 rows in keyset batches of 500, and prefixes cells that start with `=`, `+`, `-`, `@`,
tab, CR or LF (after leading spaces) with `'`. Columns: `conversion_id, created_at_utc, conversion_type,
integration, attribution_status, ft_source, ft_medium, ft_campaign, lt_source, lt_medium, lt_campaign,
landing_path, order_id, value, currency`. No click IDs, visitor IDs, session IDs or form contents.

Empty states: storage not ready (links to Diagnostics); attribution capture off; no supported plugin
detected; first-run guide with a test URL (`?utm_source=clicktrail-test&utm_medium=test&utm_campaign=setup-check`)
and a reminder about consent; filtered no-results.

The setup wizard now saves first, then redirects here and shows a one-time success notice (per-user
transient `clicutcl_wizard_done_<user_id>`, 10 minutes).

## Notices on ClickTrail Screens

`Admin_Screen` (`includes/admin/class-admin-screen.php`) answers whether the current screen is one of
ClickTrail's, the setup wizard included: its ID contains `clicutcl`. On those screens `Notice_Suppressor`
removes every callback on the admin notice actions at `in_admin_header` priority 1. A ClickTrail notice
must therefore be added to `admin_notices` later (both use `in_admin_header` priority 20) and carry the
`clicutcl-notice` class. Two do:

- the review request (below);
- the plaintext-secrets warning, `Admin::display_encryption_notice()`: shown to `manage_options` users on
  every ClickTrail site-admin screen (not the network settings page) while "Encrypt saved secrets" is requested (the setting or the
  `clicutcl_encrypt_settings_secrets` filter) and the server's OpenSSL has no AES-256-GCM. It cannot be
  dismissed, and it shows even when no secret is stored yet, because the next one saved would be plaintext.

## Review Request

`includes/admin/class-review-request.php`. Shown only to `manage_options` users, only on ClickTrail
screens (not the setup wizard), only after `Conversions_Query::has_attributed_conversion()` finds a trusted,
attributed row. Option `clicutcl_review_request` (autoload off, removed on uninstall) holds `state`
(`pending`, `dismissed`, `reviewed`, `expired`), `eligible_at` and `shown_at`. The notice expires 14 days
after first display; a negative eligibility check is cached for 12 hours in a transient. "Leave a review"
and "Dismiss" are nonce-protected `admin-post.php?action=clicutcl_review_request` links; "Leave a review"
redirects to the WordPress.org review form with `wp_safe_redirect` (host allowed for that call only).
No external request is made from PHP and no incentive is offered.

## Logs Screen

Screen:

- `page=clicutcl-logs`

Backed by:

- `includes/admin/class-log-list-table.php`
- `wp_clicutcl_events`

Header text: "Form submissions ClickTrail recorded, with the raw attribution saved for each, newest first. For a readable list of leads and orders, open Conversions." Only the form adapters write `wp_clicutcl_events` rows (`form_submission`).

Purpose:

- inspect stored event records

## Diagnostics Screen

Screen:

- `page=clicutcl-diagnostics`

Cards are grouped under four headings, with a jump link to each at the top of the screen (`nav.clicktrail-jump-nav`, anchors `#clicutcl-diag-health`, `-check`, `-debug`, `-data`):

1. **Health**: status summary, last error, WooCommerce order coverage, Endpoint Test, Conflict Scan, Queue Backlog Details, Failure Telemetry
2. **Check attribution** (read-only): Attribution Readiness, Woo Order Trace Lookup, WhatsApp Reference Lookup
3. **Debug**: Debug Logging, Recent Event Intake, Recent Dispatches
4. **Backup and data**: Backup Restore, then Data Management (purge) last

Primary functions:

- endpoint test
- conflict scan
- read-only attribution readiness analysis
- settings backup export
- settings backup restore
- Woo order trace lookup
- debug-window toggle
- queue backlog visibility
- failure telemetry summary
- recent dispatches
- local tracking data purge

Key AJAX actions:

- `clicutcl_test_endpoint`
- `clicutcl_conflict_scan`
- `clicutcl_attribution_readiness`
- `clicutcl_export_settings_backup`
- `clicutcl_import_settings_backup`
- `clicutcl_lookup_woo_order_trace`
- `clicutcl_toggle_debug`
- `clicutcl_purge_tracking_data`

Attribution Readiness accepts one bounded test JSON payload plus optional referrer, current host, and request-scoped source aliases. It checks attribution fields only; it does not verify form storage, delivery, or provider acceptance. It can suggest only `utm_source` from one recognized click-ID platform. It never invents `utm_medium` or `utm_campaign`, overwrites an observed source, persists the test input, or dispatches an event. An unresolved source macro or multiple platform signals suppresses automatic source suggestion.

Each field reports a `selection_tier`: `last_touch`, `direct`, `first_touch`, or `none`. Here `direct` means the bare current-payload key won the documented last-touch → direct → first-touch precedence; it is not a traffic-channel classification. Diagnostics may return a bounded copy-only test URL containing only observed core UTM values plus a deterministic source suggestion. Unsafe or ambiguous base URLs and invalid/macro core fields suppress the URL. The button copies only after an explicit operator action and never navigates or rewrites a live URL. This source path remains runtime-unverified until its WordPress/browser staging and browser/PHP parity checks are attached.

The Woo order trace lookup is diagnostics-only. It reads stored purchase and milestone snapshots from Woo order meta and augments them with live queue state.

## Dashboard and Site Health

Additional admin surfaces:

- dashboard widget: quick status summary
  - on WooCommerce sites, for users who can `manage_woocommerce`, an "Order Attribution" row per window (last 7 and 30 days): "x of y orders carry attribution", with orders placed without marketing consent counted separately and left out of y; hidden when WooCommerce is inactive or a window has no orders
- Site Health tests (every ClickTrail test is listed on the Status tab with a "ClickTrail" badge):
  - cache/conflict detection: the same layers as the Diagnostics conflict scan, read through the compatibility service
  - admin heartbeat visibility: informational, `good` in every state ("not recorded in the last 24 hours" is expected until a ClickTrail admin screen is opened)
  - attribution cookie visibility: informational, `good` in every state ("not in this admin request" is expected unless you arrived from a tagged link)
  - attribution capture evidence (`clicutcl_capture_evidence`): whether a stored conversion or recent WooCommerce orders carry campaign data; never `recommended` on a site without conversions (until tracking health reports whether any conversion is stored, that state shows "No stored conversion carries campaign data yet" as `good`)
  - form attribution fields (`clicutcl_form_mapping`): forms of Gravity Forms, WPForms, Formidable Forms and Forminator with all, some or none of the `ct_*` fields; not run in the weekly background check
  - integrations runtime evidence (`clicutcl_integration_evidence`): detected integrations with capture off, detected but not runtime-tested, or with stored conversions; not run in the weekly background check, because it reads the distinct integration keys of every stored conversion (no index covers them; its cost grows with the table)
  - Consent Mode verification (`clicutcl_consent_verification`): consent source against the detected consent plugins; an enabled Consent Mode always needs a browser check
  - server-side delivery queue (`clicutcl_delivery_backlog`): queue counts and pending deliveries past the retry interval; `good` while delivery is off
  - conversion semantics (`good` in both modes): which `purchase_trigger` and `thank_you_lead` apply, the migration-notes pointer in legacy mode, and a hint when a block theme's WooCommerce order-confirmation template lacks the "Additional information" block
- setup wizard step 3: with WooCommerce or EDD active, the summary adds "Purchases: counted when the order is paid" or "Purchases: counted at the thank-you page"
  - WooCommerce order attribution coverage (WooCommerce only): recommended when fewer than 50% of the last 7 days' eligible orders carry attribution, judged only from 10 eligible orders; consent-denied orders are excluded. The threshold and minimum are filterable (`clicutcl_attribution_coverage_threshold`, `clicutcl_attribution_coverage_min_orders`); there is no settings screen for them
- Site Health > Info: a ClickTrail section (administrators only) with version, schema, modules, compatibility and delivery queue state; the endpoint host and the last delivery error are left out of the copied report. Field list in `docs/guides/OPERATIONS-RUNBOOK.md`, "Site Health > Info"

## Network Settings

Multisite only.

Purpose:

- manage network-wide server-side transport defaults

The network screen still uses a classic WordPress settings form rather than the unified settings app.
