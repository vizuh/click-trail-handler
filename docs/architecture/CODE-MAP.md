# Code Map

- **Audience**: contributors, maintainers, and AI agents
- **Canonical for**: active file layout and remaining compatibility surfaces in the repository
- **Update when**: files move, new subsystems are added, or active/legacy status changes
- **Last verified against version**: `1.8.5`

This map is organized around the active code paths first, then compatibility and maintenance notes.

## Root Files

- `clicutcl.php`: plugin header, constants, bootstrap, activation, deactivation
- `config/feature-registry.json`: internal capability, destination, and adapter registry
- `config/feature-test-matrix.json`: machine-readable smoke-test matrix tied to registry IDs
- `README.md`: GitHub landing page
- `README.en.md`: English product README
- `README.pt-BR.md`: Brazilian Portuguese product README
- `CONTRIBUTING.md`: contributor workflow and docs update matrix
- `CONTRIBUTING.pt-BR.md`: contributor workflow in Brazilian Portuguese
- `AGENTS.md`: neutral AI-agent guidance for the repository
- `readme.txt`: WordPress.org readme
- `changelog.txt`: repository release notes
- `uninstall.php`: uninstall cleanup

## `docs/`

- `docs/README.md`: engineering entry point and ownership map
- `docs/architecture/`: runtime, storage, event flow, and file layout
- `docs/guides/`: admin, operations, privacy, rollout, and quality guidance
- `docs/reference/`: REST routes, hooks, integrations, and registry metadata

## Active Runtime Directories

- `.github/`: PR template and GitHub-facing contribution scaffolding

## `includes/`

### Core bootstrap

- `includes/class-clicutcl-core.php`
- `includes/class-autoloader.php`
- `includes/Core/class-attribution-cookie-reissue.php`: `Attribution_Cookie_Reissue`, the strict value check and `Set-Cookie` builder behind `POST /clicutcl/v2/cookie-refresh` (#141)
- `includes/Core/class-cookie-scope.php`: `Cookie_Scope::resolve()`, the single resolver for the `cookieDomain` localized to the four front-end scripts
- `includes/clicutcl-canonical.php`: removes tracking parameters from the core and Yoast canonical URL

### Admin

- `includes/admin/class-admin.php`
- `includes/admin/class-log-list-table.php`
- `includes/admin/class-conversions-page.php` (Conversions screen, filters, CSV export handler)
- `includes/admin/class-conversions-list-table.php` (`WP_List_Table` for the Conversions screen)
- `includes/admin/class-conversions-query.php` (touch-events SQL, trust and status rules, CSV row building)
- `includes/admin/class-admin-screen.php` (whether the current admin screen is one of ClickTrail's)
- `includes/admin/class-review-request.php` (one-time review request after the first trusted attributed conversion)
- `includes/admin/class-utm-link-builder.php` (UTM link builder logic for the ClickTrail > Link Builder screen; #261)
- `includes/admin/class-form-field-connector.php` (one-click `ct_*` field setup for Gravity Forms, WPForms Pro, Formidable, Forminator; #247)
- `includes/admin/class-sitehealth.php`
- `includes/admin/class-clicutcl-woocommerce-admin.php`
- `includes/admin/traits/trait-admin-pages.php`
- `includes/admin/traits/trait-admin-diagnostics-ajax.php` (the Conflict Scan AJAX handler and HTML renderer; the scan itself delegates to `Services\Conflict_Scan`)

### API

- `includes/api/class-tracking-controller.php`
- `includes/api/traits/trait-tracking-controller-attribution-token.php`
- `includes/api/traits/trait-tracking-controller-security.php`
- `includes/api/traits/trait-tracking-controller-debug.php`

### Tracking internals

- `includes/tracking/class-settings.php`
- `includes/tracking/class-auth.php`
- `includes/tracking/class-eventv2.php`
- `includes/tracking/class-event-translator-v1-to-v2.php`
- `includes/tracking/class-consent-decision.php`
- `includes/tracking/class-identity-resolver.php`
- `includes/tracking/class-dedup-store.php`
- `includes/tracking/class-webhook-auth.php`
- `includes/tracking/webhooks/`
- `includes/support/class-feature-registry.php`

### Intelligence and evidence contracts

- `includes/Intelligence/class-attribution-readiness-analyzer.php`: pure UTM/click-ID evidence analyzer and copy-only test URL builder
- `includes/Intelligence/class-form-readiness-analyzer.php`: pure M5 form-presence comparator; contract-only, with no live form lookup or persistence
- `includes/Intelligence/class-woo-readiness-analyzer.php`: pure M6-A Woo evidence classifier; 16 synthetic scenarios, no WordPress/Woo runtime dependency
- `includes/Intelligence/class-order-attribution-coverage.php`: read-only WooCommerce order attribution counts for the last 7 and 30 days (`wc_get_orders` count queries on HPOS, a count-only `WP_Query` on legacy post storage, 5-minute transient); feeds the dashboard widget, Diagnostics and a Site Health test

### Application services

`includes/Services/` (namespace `CLICUTCL\Services`, spec 040): read-only building blocks for the agent and CLI surfaces. Nothing here is exposed to a visitor or registered as a hook.

- `includes/Services/class-result.php`: `Result`, the envelope every service returns (`schema`, `generated_at`, `status`, `data`, `findings`, `evidence`, `warnings`, `truncated`)
- `includes/Services/class-access.php`: `Access`, the permission gate (`manage_options`; the operator mode for WP-CLI without a user)
- `includes/Services/class-redactor.php`: `Redactor`, bounding and redaction of error text, visitor text, hosts and keys
- `includes/Services/class-conflict-scan.php`: `Conflict_Scan`, the Conflict Scan moved out of the diagnostics trait; `legacy_report()` feeds the Diagnostics screen (findings now carry a stable `code`), `build()` returns the envelope
- `includes/Services/class-surfaces.php`: `Surfaces::boot()`, the seam `clicutcl.php` calls at load; it calls `register()` on the abilities registrar and the WP-CLI command class
- `includes/Services/class-status-service.php`, `class-integrations-service.php`, `class-tracking-health-service.php`, `class-attribution-summary-service.php`, `class-conversions-service.php`, `class-delivery-health-service.php`, `class-form-inspection-service.php`, `class-consent-check-service.php`, `class-compatibility-service.php`: the nine read-only services; each has `build( $input, $now )`, `input_schema()` and `output_schema()` and reuses `Conversions_Query`, `Setup_Detector`, `Form_Field_Connector`, `Order_Attribution_Coverage` and `Queue` without new SQL
- `includes/Services/class-doctor-service.php`: `Doctor_Service`, seven sections merged into one envelope (findings carry `source`)
- `includes/Services/class-operations.php`: `Operations`, the catalog (`all`, `get`, `reserved`, `export`) and `run()`, the single place that checks access, validates and clamps input and calls a service
- `includes/Services/class-core-operations.php`: `Core_Operations`, the ten core operation definitions (id, ability name, CLI path, schemas)
- `includes/Services/class-repair-operations.php`: `Repair_Operations`, the provider that supplies `plan-repair` (spec 044)
- `includes/Services/class-repair-planner.php`: `Repair_Planner`, builds repair proposals with a before/after diff; writes nothing ([REPAIR-PLANS.md](../reference/REPAIR-PLANS.md))
- `docs/reference/agent-operations/core.json`, `repair.json`: the exported catalogs; contract in [APPLICATION-SERVICES.md](../reference/APPLICATION-SERVICES.md)

`includes/Abilities/class-registrar.php` (spec 041): `Registrar`, registers the `clicktrail` category and one ability per catalog operation with the WordPress Abilities API (6.9+), only when `feature_flags.abilities_enabled` is on ([ABILITIES.md](../reference/ABILITIES.md)).

`includes/CLI/class-commands.php` (spec 042): `Commands`, the `wp clicktrail` commands, one per catalog operation, with JSON output and exit codes 0 / 1 / 2 ([WP-CLI.md](../reference/WP-CLI.md)).

`includes/tracking/class-interaction-classifier.php` (spec 045): classifies the interaction type and conversion origin stored with each conversion.

Outside the plugin zip (excluded by `.distignore`):

- `skills/`: the `clicktrail-*` agent skills and their README ([AGENT-SKILLS.md](../reference/AGENT-SKILLS.md))
- `tools/qa/playground/`: the WordPress Playground compatibility lab ([COMPATIBILITY-LAB.md](../reference/COMPATIBILITY-LAB.md))

### Server-side delivery

- `includes/server-side/class-dispatcher.php`
- `includes/server-side/class-queue.php`
- `includes/server-side/class-event.php`
- `includes/server-side/class-settings.php`
- `includes/server-side/class-pinterest-capi-adapter.php`
- `includes/server-side/class-tiktok-events-api-adapter.php`
- adapter classes under `includes/server-side/`

### Integrations

- `includes/integrations/class-form-integration-manager.php`
- `includes/integrations/class-woocommerce.php`
- `includes/integrations/class-edd.php`
- `includes/integrations/class-ultimate-member.php`: Ultimate Member registration attribution (user meta + one `sign_up` dispatch), registered from the core bootstrap when `UM_VERSION` and `UM()` exist
- `includes/integrations/class-nitropack-compat.php`
- `includes/integrations/class-optimizer-compat.php`
- `includes/integrations/forms/`: one `class-<plugin>-adapter.php` per form plugin on `Abstract_Form_Adapter`, listed in `Form_Integration_Manager` (e.g. `class-everest-forms-adapter.php`, Everest Forms)

### Modules

- `includes/Modules/consent-mode/`
- `includes/Modules/GTM/`
- `includes/Modules/Events/`

### Utilities and DB

- `includes/database/class-installer.php`
- `includes/database/class-whatsapp-ref-store.php`: WhatsApp reference-code table (`clicutcl_whatsapp_refs`)
- `includes/settings/class-attribution-settings.php`
- `includes/utils/class-attribution.php`
- `includes/utils/class-cleanup.php`
- `includes/privacy/class-privacy-handler.php`
- `includes/privacy/class-user-registration-privacy.php`: exporter, eraser, retention and purge-all for the registration user meta (exact-key allowlist)

## `assets/`

### Active frontend assets

- `assets/js/clicutcl-attribution.js`
- `assets/js/clicutcl-events.js`
- `assets/js/clicutcl-consent-bridge.js`
- `assets/js/clicutcl-consent.js`
- `assets/css/clicutcl-consent.css`

### Active admin assets

- `assets/js/admin-settings-app.js`
- `assets/js/admin-diagnostics.js`
- `assets/js/admin-sitehealth.js`
- `assets/css/admin.css`
- `assets/css/admin-refresh.css`: compiled visual layer for Settings, Link Builder, Conversions, Logs, and Diagnostics (source in `tools/admin-css/`)
- `assets/fonts/urbanist-latin-var.woff2` and `assets/fonts/OFL.txt`: bundled admin font

### Branding

- `assets/vizuh-logo.png`

## `tools/`

- `tools/qa/smoke.js`: structural smoke harness for registry-backed capabilities
- `tools/qa/check-typing-policy.php`: repository typing policy check
- `tools/qa/consent-bridge.test.js`, `tools/qa/cmp-transition.test.js`, `tools/qa/hubspot-form-capture.test.js`: consent bridge, CMP transition, and HubSpot embedded form capture checks (`npm run test:consent`); the server applies the same source ranking, pinned with the bridge's source lists in `tests/unit/ConsentGateAgreementTest.php`
- `tools/qa/consent-token.test.js`: every plain and JSON consent cookie value through the bridge, the banner script and the two script fallbacks (`npm run test:consent`); the PHP readers run the same `tests/fixtures/consent-token/cases.json` in `tests/unit/ConsentTokenParityTest.php`
- `tools/qa/payment-referrer.test.js`: payment-return referrer checks for the attribution script (`npm run test:attribution`)
- `tools/qa/cookie-reissue.test.js`: restore from the localStorage mirror and the re-issue request/marker (`npm run test:attribution`); PHP side in `tests/unit/AttributionCookieReissueTest.php`; wire proof in `tools/qa/e2e/cookie-reissue.sh`
- `tools/qa/cookie-scope.test.js`: cookie `domain` attribute and one-time scope migration across the four scripts (`npm run test:attribution`); PHP side in `tests/unit/CookieScopeSettingsTest.php`
- `tools/qa/whatsapp-handoff.test.js`: WhatsApp click event and `Ref: CT-` reference checks (`npm run test:attribution`, `npm run test:consent`)
- `tools/admin-css/`: Tailwind source, config, and `check-scope.js` for `assets/css/admin-refresh.css` (`npm run build:admin-css`)
- `tools/release/`: packaging (`make-zip.js`, `make-zip.ps1`) and WordPress.org asset validation

## Active Data Surfaces

- option keys:
  - `clicutcl_attribution_settings`
  - `clicutcl_consent_mode`
  - `clicutcl_gtm`
  - `clicutcl_server_side`
  - `clicutcl_server_side_network`
  - `clicutcl_tracking_v2`
- DB tables:
  - `wp_clicutcl_events`
  - `wp_clicutcl_queue`
  - `wp_clicutcl_touch_events`
  - `wp_clicutcl_whatsapp_refs`

## Compatibility and Legacy Surfaces

- The legacy v1 log controller is absent from the current tree; `clicutcl/v2` via `Tracking_Controller` is the only registered REST surface.
- The `clicutcl_tracking_v2` option remains as an internal settings-compatibility store; it is not a legacy REST route.
