# Feature Specification: WP Consent API service-level consent and cookie disclosure

**Feature Branch**: `feat/wp-consent-api-service-consent`

**Created**: 2026-12-09

**Status**: Implemented in the PR from branch `ccr-91ff6eaf-3k60n9-wpca-service-consent` (US1 and US2), with the FR-005 default (one service `ClickTrail` that sets both signals) and the FR-006 default (an explicit service grant overrides a denied `marketing` category). The banner cookie is registered when the built-in banner can load, which is `auto` or `plugin` (US1.3 named only `plugin`). Vendor facts were re-read from WP Consent API 2.1.0 on 2026-12-10. Verified by PHPUnit and Node VM tests only. Unverified: a live WP Consent API site (SC-003), how banners show the `ct_thankyou_lead_<path>` pattern entry, and whether any shipped banner calls `wp_set_service_consent()`.

**Input**: GitHub issue [#245](https://github.com/vizuh/click-trail-handler/issues/245), remaining scope only. Category consent shipped in 1.15.0 (#254, `changelog.txt:15`). The issue comment keeps #245 open for service-level consent and notes that registering ClickTrail's cookies is a disclosure change that needs its own PR.

## Context

- Today the bridge reads only `<prefix>_marketing` and `<prefix>_statistics` and returns until marketing is `allow` or `deny` (`assets/js/clicutcl-consent-bridge.js:515-534`). It does not call `wp_has_consent()` because that returns true with no consent type or in opt-out before any choice (`:509-514`; vendor `assets/js/wp-consent-api.js:90-111`). The only PHP touch point is the compatibility filter `wp_consent_api_registered_{$plugin}` (`includes/Modules/consent-mode/class-consent-mode.php:69`), and `docs/reference/INTEGRATIONS.md:553-559` states that service consent is not read because ClickTrail registers no cookies.
- Vendor facts (2.1.0):
  - `wp_add_cookie_info( string $name, string $plugin_or_service, string $category, string $expires, string $cookie_function, string $collected_personal_data = '', bool $member_cookie = false, bool $administrator_cookie = false, string $type = 'HTTP', string $domain = '' )` (`inc/api-functions.php:392-394`). Entries are keyed by `$name`, so a later call with the same name replaces the earlier one (`inc/class-wp-consent-api-cookie-info.php:85-103`). `$type` is documented as `HTTP`, `LOCALSTORAGE` or `API` (`:82`); there is no session-storage type. An unknown category becomes `functional` (`inc/api-functions.php:127-133`); valid categories are `functional`, `preferences`, `statistics`, `statistics-anonymous`, `marketing` (`inc/class-wp-consent-api-config.php:78-89`).
  - Services reach JavaScript as `consent_api.services`, an array of `{ name, category }` built from the registered `plugin_or_service` values, skipping administrator cookies (`inc/api-functions.php:66`, `inc/class-wp-consent-api-cookie-info.php:185-200`), localised on `wp_enqueue_scripts` at priority `PHP_INT_MAX - 100` (`inc/api-functions.php:44-70`). A service's category is the most privacy-impacting category among its cookies, `marketing` when unknown (`inc/class-wp-consent-api-cookie-info.php:141-162`). The vendor readme registers on `plugins_loaded` (`readme.txt:227-232`).
  - Explicit service decisions live in the `<prefix>_consented_services` cookie, a JSON object `{ service: bool }` (`assets/js/wp-consent-api.js:66-75`; PHP `inc/api-functions.php:293-320`). Prefix default `wp_consent`, filter `wp_consent_cookie_prefix` (`inc/class-wp-consent-api-config.php:64-69`).
  - `wp_has_service_consent()` returns the explicit value, else falls back to the service's category through `wp_has_consent()` (JS `assets/js/wp-consent-api.js:22-39`, PHP `inc/api-functions.php:209-238`). `wp_is_service_denied()` is true only for an explicit `false` (JS `:44-59`, PHP `inc/api-functions.php:252-281`).
  - Change signal: JS `wp_set_service_consent()` dispatches `wp_consent_api_status_change_service` on `document` with `detail = { service, value }` (`assets/js/wp-consent-api.js:78-81`). The PHP setter fires an action of the same name, only when the value changed (`inc/api-functions.php:322-327`). The readme names the PHP action `wp_consent_service_changed` (`readme.txt:77`, `:290`); the source does not fire that name.
  - The vendor JS reads cookies without URL-decoding (`assets/js/wp-consent-api.js:160-172`), while PHP `setcookie()` URL-encodes the JSON. The bridge's `readCookie()` decodes (`assets/js/clicutcl-consent-bridge.js:351-366`).

## User Scenarios & Testing *(mandatory)*

### User Story 1 - ClickTrail's storage is disclosed through WP Consent API (Priority: P1)

A site uses a banner that lists cookies from WP Consent API. ClickTrail's keys appear with an accurate purpose, lifetime and category, under one service name.

**Independent Test**: PHPUnit with a stub `wp_add_cookie_info()` recording calls.

**Acceptance Scenarios**:

1. **Given** `wp_add_cookie_info()` exists, **When** ClickTrail boots, **Then** it registers each key in the storage inventory (`docs/guides/SECURITY-PRIVACY.md:115-130`) that the current settings can write, with service `ClickTrail`, the inventory category mapped Marketing to `marketing`, Statistics to `statistics`, Necessary to `functional`, the inventory lifetime as `$expires` and purpose as `$cookie_function`.
2. **Given** a key is a cookie (`attribution`, `ct_session`, `ct_session_id`, `ct_visitor_id`, `ct_consent_state`, the banner cookie), **Then** `$type` is `HTTP`; a key held only in browser storage uses `LOCALSTORAGE` and its purpose says whether it is local or session storage.
3. **Given** WhatsApp append is off, re-issue is off, or the consent source is not `plugin`, **Then** `ct_wa_ref`, `ct_cookie_reissue` or the banner cookie is not registered. The banner cookie is registered under its configured name (`includes/Modules/consent-mode/class-consent-mode-settings.php:75`, `:236-237`).
4. **Given** WP Consent API is not active, **Then** nothing is called and no error is raised.
5. **Given** the page loads, **Then** `consent_api.services` contains `{ name: 'ClickTrail', category: 'marketing' }`.

### User Story 2 - The bridge honours a service decision, category as fallback (Priority: P1)

**Independent Test**: extend `tools/qa/consent-bridge.test.js` with `consent_api`, the vendor functions and the cookies stubbed.

**Acceptance Scenarios**:

1. **Given** source `wp_consent_api` or `auto` and `<prefix>_consented_services` = `{"ClickTrail":true}`, **Then** the bridge resolves granted even when no category cookie is set.
2. **Given** `{"ClickTrail":false}` and `<prefix>_marketing=allow`, **Then** the bridge resolves denied.
3. **Given** no `ClickTrail` key, **Then** behaviour is exactly the 1.15.0 category read.
4. **Given** granted, **When** `wp_consent_api_status_change_service` fires with `{ service: 'ClickTrail', value: false }`, **Then** the bridge resolves denied with force and the existing withdrawal clears storage. An event for another service is ignored.
5. **Given** a PHP-set, URL-encoded services cookie, **Then** it parses the same as a JS-set one; malformed JSON counts as no service decision.

### Edge Cases

- `attribution` lives in a cookie, `localStorage` and `sessionStorage` but can be registered once (one entry per name); its purpose lists all three.
- `ct_thankyou_lead_<path>` is a key family; it is registered once with a pattern name and the purpose says so. How banners display it is unverified.
- `ct_scope_probe` is written and removed in one call (`docs/guides/SECURITY-PRIVACY.md:134`); it is registered as `functional` with that lifetime so the disclosure is complete.
- With `cookie_scope = domain` the cookie domain differs from `site_url()`. `$domain` is passed through `esc_url_raw()` (`inc/class-wp-consent-api-cookie-info.php:100`), so a bare `.example.com` may not survive; leave it empty unless a test shows otherwise.
- Whether any shipped banner plugin calls `wp_set_service_consent()` is unverified; without one, US2 never triggers and the category read applies.

## Requirements *(mandatory)*

### Functional Requirements

- **FR-001**: Registration MUST run only when `function_exists( 'wp_add_cookie_info' )`, before `wp_enqueue_scripts` (`plugins_loaded` or `init`), next to the existing compatibility filter.
- **FR-002**: The registered list MUST come from one PHP source, and a test MUST compare it with the storage-inventory table between the `storage-inventory` markers, failing when a key is missing or its category differs.
- **FR-003**: `$collected_personal_data` names the pseudonymous data held (visitor ID, session ID, ad click IDs, landing page and referrer) for Marketing and Statistics keys, and is empty for consent-decision keys.
- **FR-004**: The bridge MUST read the explicit service value from `<prefix>_consented_services` itself, not through `wp_has_service_consent()`, whose fallback reaches `wp_has_consent()` and its default-true cases.
- **FR-005**: An explicit service value sets both ClickTrail signals. [NEEDS CLARIFICATION: one service for both marketing and analytics, or two services (for example `ClickTrail attribution` and `ClickTrail analytics`)? Recommended default: one service `ClickTrail`; its explicit value sets both signals, absent falls back to the category read.]
- **FR-006**: Precedence follows the API: an explicit service value wins over the category in both directions. [NEEDS CLARIFICATION: may an explicit service grant override a denied `marketing` category? Recommended default: yes, as `wp_has_service_consent()` does (`inc/api-functions.php:231-237`).]
- **FR-007**: The bridge MUST listen to `wp_consent_api_status_change_service` on `document` in `wp_consent_api` and in `auto` mode (where it already binds the category listener, `assets/js/clicutcl-consent-bridge.js:699-703`).
- **FR-008**: No PHP consent read changes: the server keeps reading `ct_consent_state`, which the bridge writes.
- **FR-009**: Docs: `docs/reference/INTEGRATIONS.md` (consent section), `docs/guides/SECURITY-PRIVACY.md` (WP Consent API note, inventory), `docs/reference/HOOKS-REFERENCE.md` if a filter is added, `changelog.txt`, readmes.

## Success Criteria *(mandatory)*

- **SC-001**: PHPUnit: registration matches the inventory for each settings combination, and nothing is called without the API.
- **SC-002**: Node: the five US2 scenarios plus the 1.15.0 category cases unchanged.
- **SC-003**: Live run with WP Consent API 2.1.0 and one banner that sets service consent shows ClickTrail listed and a service denial withdrawing storage. Until then: source-present / runtime-unverified.

## Assumptions

- Service names are free text matched exactly; `wp_validate_consent_service()` only sanitises unregistered names (`inc/api-functions.php:143-153`).
- Category consent behaviour from 1.15.0 stays as documented in `docs/reference/INTEGRATIONS.md:553-562`.
