# WordPress runtime and this repository

## Entry points that call code by name

A WordPress plugin is mostly called by name: the core, other plugins, the browser and site
owners' own setups reach code that no static call graph shows. Check every row before you call
anything unused or safe to rename.

| Entry point | How it is wired |
|---|---|
| Actions and filters | `add_action( 'hook', array( $this, 'method' ) )`, `'Class::method'`, closures; hook names can be built by concatenation (`'save_post_' . $type`) |
| The plugin's own hooks | `do_action( 'clicutcl_*' )` and `apply_filters( 'clicutcl_*' )`: API for other people's code, listed in `docs/reference/HOOKS-REFERENCE.md` |
| Admin AJAX | `wp_ajax_<action>` (logged-in users) and `wp_ajax_nopriv_<action>` (any visitor) |
| REST routes | `register_rest_route()` with `callback` and `permission_callback`, listed in `docs/reference/REST-API.md` |
| Cron and Action Scheduler | `wp_schedule_event()` plus an `add_action()` on the event name; `as_schedule_*()` and `as_enqueue_async_action()`; the `cron_schedules` filter |
| Lifecycle | `register_activation_hook()` and `register_deactivation_hook()` in `clicutcl.php`; `uninstall.php` |
| Admin screens | `add_menu_page()` and `add_submenu_page()` callbacks, `add_meta_box()`, list-table column hooks |
| Settings, privacy and Site Health APIs | `register_setting()` sanitize callbacks; `wp_privacy_personal_data_exporters` and `_erasers`; `site_status_tests` |
| Other plugins' hooks | WooCommerce, Easy Digital Downloads, every supported form plugin (one adapter each in `includes/integrations/forms/`) and the cache and optimizer plugins whose exclusion filters the plugin joins |
| Runtime dispatch | `call_user_func()`, `$callable()`, `method_exists()` and `is_callable()` guards, names built from a prefix such as `'ct_' . $key` |
| Autoloading | `spl_autoload_register()` maps class names to files, so a file nobody `require`s is not dead |
| Browser scripts | handles registered and enqueued by name; data passed by `wp_localize_script()` into globals |
| Browser globals | `window.ClickTrail*` and `window.clicutcl*`, read by other scripts and by site owners' tag setups |
| dataLayer events | event names and parameters read by Google Tag Manager containers outside this repository |
| Hidden form fields | `ct_*` field names saved inside site owners' form configurations (`docs/reference/INTEGRATIONS.md`) |

Searches, from the repository root (each only reads):

```bash
# Every hook name the plugin listens to, most used first. A name ending in "_" is built by concatenation.
git grep -h -o -E "add_(action|filter)\(\s*['\"][^'\"]+['\"]" -- includes clicutcl.php \
  | sed -E "s/.*['\"]([^'\"]+)['\"]$/\1/" | sort | uniq -c | sort -rn
# The plugin's own hooks (public API).
git grep -n -E "(do_action|apply_filters)\(\s*'clicutcl" -- includes
# AJAX actions, REST routes, cron, Action Scheduler, lifecycle, screens, settings, privacy, Site Health.
git grep -n -E "wp_ajax_|register_rest_route|wp_schedule_|as_schedule_|as_enqueue_|cron_schedules" -- includes
git grep -n -E "register_(activation|deactivation)_hook|add_(sub)?menu_page|add_meta_box|register_setting|wp_privacy_personal_data|site_status_tests" -- includes clicutcl.php
# Autoloaders, script handles and localized data.
git grep -n -E "spl_autoload_register|wp_(register|enqueue)_script|wp_localize_script" -- includes clicutcl.php
# Browser globals.
git grep -h -o -E "window\.(ClickTrail|clicutcl)[A-Za-z0-9_]*" -- assets/js | sort -u
# dataLayer and hidden-field contracts are pinned by tests, not found by search:
#   tests/unit/WooCommerceDataLayerContractTest.php, tools/qa/gtm-starter-kit.test.js,
#   includes/admin/class-form-field-connector.php (STANDARD_KEYS)
```

What no search sees: site owners' custom code using the plugin's hooks, GTM containers, saved form
configurations, options and tables on live sites, and other plugins. Treat every name in those
places as a public contract.

## This repository's protected invariants

Each row names where the invariant lives, the canonical doc, and the tests that pin it today. A
slice that touches a row is R3 (`references/risk-model.md`). If the tests listed do not cover the
part you are changing, the slice adds that test first.

| Invariant | Code | Canonical doc | Tests |
|---|---|---|---|
| Isolation: per-site data, network-wide uninstall | `uninstall.php`, `includes/utils/class-cleanup.php`, `includes/database/class-installer.php` | `docs/architecture/DATA-MODEL.md` (Uninstall Behavior) | `UninstallCompletenessTest` |
| Authorization: admin AJAX capability and nonce | `includes/admin/class-admin.php`, `includes/admin/traits/` | `docs/guides/SETTINGS-AND-ADMIN.md` | `ConflictScanAjaxTest` (capability and nonce failures) |
| Authorization: REST permission callbacks and route flags | `includes/api/class-tracking-controller.php` | `docs/reference/REST-API.md` | `RestAuthPermissionsTest`, `RouteFlagGatingTest` |
| Authorization: webhook signatures | `includes/tracking/class-webhook-auth.php` | `docs/guides/SECURITY-PRIVACY.md` (Webhook Security) | `BoundarySecurityTest`, `CalendlyWebhookTest`, `HubSpotWebhookTest` |
| Credentials: stored secrets, masked for admin clients | `includes/tracking/class-settings.php` | `docs/guides/SECURITY-PRIVACY.md` (Secret Storage) | `AdminSettingsSaveTest` (secret round trip) |
| Attribution: capture, touches, click ids, cookies | `assets/js/clicutcl-attribution.js`, `includes/Core/class-attribution-provider.php` | `docs/architecture/DATA-MODEL.md`, `docs/reference/INTEGRATIONS.md` | `ClickIdPrecedenceTest`, `AttributionCookieReissueTest`, `tools/qa/last-touch-replacement.test.js`, `paid-markers.test.js`, `cookie-scope.test.js`, `cookie-reissue.test.js` |
| Attribution: cache-safe form render, cookie wins at submit | `includes/integrations/forms/` | `docs/guides/SECURITY-PRIVACY.md` (Cached Server-Rendered Attribution) | `SubmittedAttributionResolverTest`, the `*SubmissionRefreshTest` files, `tools/qa/fill-marker.test.js` |
| Idempotency: one lead, one purchase, one dispatch | `includes/tracking/class-claim-lock.php`, `includes/tracking/class-dedup-store.php`, `includes/integrations/class-woocommerce.php`, `includes/integrations/class-edd.php` | `docs/architecture/DATA-MODEL.md` (claim locks) | `FormSubmissionDedupeTest`, `WooCommercePurchaseDispatchLockTest`, `DedupStoreTest`, `ClaimLockCleanupTest`, `EddIntegrationTest`, `tools/qa/form-lead-dedupe.test.js`, `thank-you-semantics.test.js` |
| Retries: queue backoff, terminal state, breaker | `includes/server-side/class-queue.php`, `includes/server-side/class-dispatcher.php` | `docs/guides/OPERATIONS-RUNBOOK.md` | `QueueRetryTest`, `QueueProcessTest`, `QueueProcessingTest`, `DeliveryBreakerTest` |
| Privacy: consent decides capture and storage | `includes/Consent/`, `includes/tracking/class-consent-decision.php`, `includes/server-side/class-consent.php`, `includes/Modules/consent-mode/`, `assets/js/clicutcl-consent-bridge.js` | `docs/guides/SECURITY-PRIVACY.md` (Consent Model), `docs/guides/CONSENT-DECISION-V1.md` | `ConsentDecisionV1Test`, `ConsentDefaultBeforeGtmTest`, `WooCommerceConsentBoundaryTest`, `WpConsentApiCookiesTest`, `tools/qa/consent-bridge.test.js`, `cmp-transition.test.js` |
| Privacy: minimisation, redaction, export and erase | `includes/privacy/` | `docs/guides/SECURITY-PRIVACY.md` (Data Minimization, Sensitive Query Redaction) | `PrivacyEventMatchTest`, `SensitiveQueryRedactionTest`, `WooOrderPrivacyTest`, `EddOrderPrivacyTest`, `UserRegistrationPrivacyTest`, `tools/qa/sensitive-query.test.js` |
| Observability without leaks | `includes/admin/traits/trait-admin-diagnostics-ajax.php`, `includes/admin/class-sitehealth.php` | `docs/guides/SECURITY-PRIVACY.md` (Diagnostics Privacy Posture), `docs/guides/OPERATIONS-RUNBOOK.md` | `ConflictScanAjaxTest`, `AttributionReadinessDiagnosticsContractTest`, `tools/qa/conflict-scan-errors.test.js` |
| Public contracts: adapter lists, dataLayer, envelope, JS and PHP parity | `includes/integrations/class-form-integration-manager.php`, `includes/tracking/class-settings.php` | `docs/reference/HOOKS-REFERENCE.md`, `docs/reference/MARKETING-TRAIL-ENVELOPE.md` | `FormPlatformRegistryContractTest`, `WooCommerceDataLayerContractTest`, `MarketingTrailEnvelopeTest`, `AiChannelParityTest`, `tools/qa/gtm-starter-kit.test.js` |

PHP tests are in `tests/unit/`; JS tests are in `tools/qa/`. This table was checked against the tree
at commit `95172ec`. Files move: confirm a path with `git ls-files` before relying on it, and
correct this table in the same PR when it is wrong.
