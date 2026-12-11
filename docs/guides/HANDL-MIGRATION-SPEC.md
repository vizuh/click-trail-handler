# HandL UTM Grabber migration feasibility (audit, read-only)

> **Provenance:** read-only audit generated 2026-12-11 against `main` @ `95172ec` (before the schema v6 / Conversions
> branch). Line numbers refer to that commit. Findings marked Unverified were not run. Treat this as an input to planning,
> not as release evidence.
> **Scope:** feasibility and a read-only detection/migration spec. Nothing here is implemented. No HandL code was copied
> or downloaded; external facts come from public pages cited inline. The assistant must never disable HandL, delete its
> options or cookies, rewrite form mappings or import historical personal data automatically.


Repo state audited: `main` @ `95172ec` (2026-12-10). External pages retrieved 2026-12-11. Nothing in the repo was edited.

Evidence labels used below: **tested** (implemented, with the test file named), **runtime-unverified** (implemented, no test or live run found), **documented-not-implemented**, **missing**, **unknown**.

## 1. Existing HandL awareness in the repo

A case-insensitive grep for `handl`, excluding `handle` / `handler` / `handling` / `handled`, finds **no runtime code**. Every hit is a comment, a test message or competitive research:

| Location | Nature |
|---|---|
| `tests/unit/FormidableSubmissionRefreshTest.php:335` | Assertion message: "utm_content reaches the entry (the HandL pitfall)" |
| `tools/qa/e2e/fixtures.php:144` | Comment pointing to the HandL "utm_content not passing" report (#169) |
| `docs/guides/COMPETITOR-MAP-2026-08-22.md:12,61,70-112,438-442` | Competitor profile, based on public statements only (`:89`) |
| `docs/guides/COMPETITOR-ROADMAP-2026-08-22.md:52,70-77` | Lessons taken from HandL support threads |
| `docs/guides/COMPETITOR-GTM-2026-08-22.md:36,46` | GTM positioning |
| `docs/guides/COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md:14,77` | Positioning: "do not copy unbounded breadth or internal-link mutation" |

**Status: missing.** No code detects HandL, reads its cookies or options, or migrates from it.

- `Setup_Detector` checks form builders, caching plugins, CMPs and call-tracking plugins (`includes/admin/class-setup-detector.php:42-63`, `:411-440`). It does not check other attribution plugins.
- The Conflict Scan has no HandL finding either (`includes/admin/traits/trait-admin-diagnostics-ajax.php:902-1077`).

## 2. External facts

| # | Fact | Source URL | Retrieved |
|---|---|---|---|
| E1 | The readme says: Stable tag 2.9.19, Tested up to 7.1, Requires PHP 5.4 | https://plugins.svn.wordpress.org/handl-utm-grabber/trunk/readme.txt (lines 1-7) | 2026-12-11 |
| E2 | The plugin page shows Version 2.9.19, "Last modified: November 30, 2026" and "Active installations 10,000+". The description claims "250,000" sites, which conflicts with that count. | https://wordpress.org/plugins/handl-utm-grabber/ | 2026-12-11 |
| E3 | The free plugin captures `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content` and `gclid`, plus landing page and referrer, and stores them in first-party cookies | readme.txt lines 18, 24-27, 116 | 2026-12-11 |
| E4 | Free-plugin cookies last 30 days. V3 (paid) makes the duration configurable. | readme.txt line 119 | 2026-12-11 |
| E5 | First-touch and last-touch fields, extra click IDs (`fbclid`, `msclkid`) and custom parameters are listed as V3 (paid) features | readme.txt lines 79-84 | 2026-12-11 |
| E6 | Cookie names in the vendor docs: `utm_campaign`, `utm_source`, `utm_term`, `utm_medium`, `utm_content`, `gclid`, `first_utm_campaign`, `first_utm_source`, `first_utm_term`, `first_utm_medium`, `first_utm_content`, `handl_original_ref`, `handl_landing_page`, `handl_ip`, `handl_ref`, `handl_url`, `organic_source`, `gaclientid`, plus "all the custom parameters created by you". The docs book is titled "Getting Started with HandL UTM Grabber V3", so which of these the free plugin sets is **unknown**. | https://docs.utmgrabber.com/books/102-getting-started-with-handl-utm-grabber-v3/page/im-on-cloudfront/export/plaintext and https://docs.utmgrabber.com/books/102-getting-started-with-handl-utm-grabber-v3/page/i-am-with-flywheel/export/html | 2026-12-11 |
| E7 | `handl_original_ref` and `handl_landing_page` hold first touch. `handl_ref` and `handl_url` hold last touch (referrer, and the conversion page). | https://docs.utmgrabber.com/books/102-getting-started-with-handl-utm-grabber-v3/page/what-is-the-difference-between-all-the-handl-params/export/plaintext | 2026-12-11 |
| E8 | Documented shortcodes: `[utm_source]` (screenshot 9 caption), `[handl_landing_page]` and `[handl_url]` (changelog), `[username]` and `[email]` (changelog). The changelog also mentions a "Cookie declaration shortcode" without naming it. | readme.txt lines 143, 382, 400, 178 | 2026-12-11 |
| E9 | Ninja Forms merge tags take the form `{handl:utm_campaign}` | readme.txt line 376 | 2026-12-11 |
| E10 | Contact Form 7 form tags look like `[hidden utm_source_cf7 utm_source_cf7-{formid} class:utm_source id:utm_source]`. The same pattern covers `utm_medium`, `utm_term`, `utm_content`, `utm_campaign` and `gclid`. Mail tags look like `[utm_source_cf7]`. | https://docs.utmgrabber.com/books/contact-form-7-integration/page/contact-form-7-utm-tracking | 2026-12-11 |
| E11 | Gravity Forms setup: a Hidden field with "Allow field to be populated dynamically" on and the shortcode in "Parameter Name". The page shows only `utm_campaign`. | https://docs.utmgrabber.com/books/gravity-forms-integration/page/gravity-forms-integration | 2026-12-11 |
| E12 | WPForms: "map a hidden field default value to utm_campaign" (screenshot 16 caption). The exact default-value syntax is **unknown**. | readme.txt line 150 | 2026-12-11 |
| E13 | One-click form setup is available for CF7, Gravity Forms, Ninja Forms, Elementor, WPForms, Fluent Forms and Formidable. The rendered field names this produces are **unknown**, except for CF7 (E10). | readme.txt lines 107, 172 | 2026-12-11 |
| E14 | "Append UTM" adds UTM variables to all links on the site. 2.9.18 extended it to cached pages and "more links". | readme.txt line 162 and the plugin page changelog (2.5, 2.9.18) | 2026-12-11 |
| E15 | Consent: HandL integrates with WP Consent API (2.9.11). It has a built-in consent banner that can act as a WP Consent API consent tool (2.9.15). Withdrawing consent removes its attribution cookies (2.9.15). | readme.txt lines 176-179, 195 | 2026-12-11 |
| E16 | An httponly cookie setting exists, and the default is `httponly=false` (2.7.30) | readme.txt line 265 | 2026-12-11 |
| E17 | A "Zapier webhook URL in HandL Options" exists (screenshot 17). **No option names (`wp_options` keys) are publicly documented** on any page fetched. | readme.txt line 151 and the plugin page | 2026-12-11 |
| E18 | Optional MCP and Weekly Snapshot features send the site URL and email to utmgrabber.com when turned on | readme.txt line 101 | 2026-12-11 |

**Fetch notes:**
- The CF7 "export/html" book (https://docs.utmgrabber.com/books/contact-form-7-integration/export/html) came back truncated. It ended in an embedded image, so the single-page CF7 doc (E10) was used instead.
- The plugin source in SVN was **not** read. HandL code was neither inspected nor copied. Facts marked unknown above would need either vendor docs or a live install to settle.

## 3. ClickTrail's own names (repo facts)

**Cookies and storage.** The repo uses these names (`docs/architecture/DATA-MODEL.md:123,357-362,378`):
- attribution cookie `attribution`, plus the legacy `ct_attribution`
- `ct_consent`, `ct_session`, `ct_consent_state`
- `ct_visitor_id` / `ct_session_id` cookies and storage keys

None of these match a HandL cookie name in E6.

**Form fields.** ClickTrail fields are named `ct_<key>`, with `<key>` taken from `Attribution_Provider::get_field_mapping()` (`includes/Core/class-attribution-provider.php:348-388`). Examples: `ct_ft_source`, `ct_lt_source`, `ct_gclid`. The adapter prefix is `ct_` (`includes/integrations/forms/class-abstract-form-adapter.php:49`). Builder rules are in `docs/reference/INTEGRATIONS.md:177-178,247-269,281`.

| Path | Which names it touches | Status |
|---|---|---|
| CF7 adapter | Only `ct_\w+` names referenced in the form (`includes/integrations/forms/class-cf7-adapter.php:118`) | Tested per adapter (see `docs/reference/INTEGRATIONS.md:338-339`) |
| Gravity Forms adapter | Only fields with dynamic population on and parameter name `ct_<key>` (`includes/integrations/forms/class-gravity-forms-adapter.php:175-214`) | Unit-tested with stubs. Gravity Forms is never run live (`docs/reference/INTEGRATIONS.md:7`). |
| Browser form injector, **plain names** | Also fills bare `utm_source` … `utm_marketing_tactic` with the **first-touch** value (`assets/js/clicutcl-attribution.js:14-24,1544-1547`) | See the next row for test coverage |
| | Fills bare click-ID names such as `gclid`, `fbclid` (`:1551`) | |
| | Fills bare browser-ID names such as `fbp`, `ga_client_id` (`:1566-1567`) | |
| | Fields are found by the `name` attribute (`:1536-1538`) | |
| Plain-name safety rule | A plain-named field that already holds a value is not overwritten unless `inject_overwrite` is on (`assets/js/clicutcl-attribution.js:1613-1622`; `includes/class-clicutcl-core.php:467-468`). `enable_js_injection` defaults to true and `inject_overwrite` to false. | **Tested**: `tools/qa/cmp-transition.test.js:337-360` asserts "site-supplied value is never overwritten" for an `input[name="utm_source"]` |
| Link decoration | Off by default (`includes/class-clicutcl-core.php:472`). Adds UTMs only when the link has none (`assets/js/clicutcl-attribution.js:2043-2044`). | Covered in `tools/qa/cmp-transition.test.js` (grant and withdrawal). Interaction with HandL is runtime-unverified. |
| Shortcodes | ClickTrail registers none (no `add_shortcode` in `includes/`) | n/a |

## 4. Compatibility analysis (running both plugins)

| Surface | Conflict? | Reasoning | Evidence level |
|---|---|---|---|
| Cookies | **No name collision** | HandL uses bare names such as `utm_source` and `handl_*` (E6). ClickTrail uses `attribution` and `ct_*` (DATA-MODEL `:357-362`). Both set their cookies independently, so cookie count and size per request roughly add up. | Name comparison is documented. Combined behaviour is runtime-unverified. |
| CF7 fields | **No collision expected** | HandL posts `utm_source_cf7` etc. (E10), with HTML `id`/`class` `utm_source`. ClickTrail's injector matches by `name` only, and the CF7 adapter only touches `ct_*`. | Runtime-unverified |
| Gravity Forms | **No collision expected** | HandL uses parameter name `utm_campaign` (E11). ClickTrail fills only parameter names of the form `ct_<key>`. GF renders inputs as `input_N`, so the bare-name JS injector does not match them. | Runtime-unverified (no live GF run) |
| Hand-coded or other fields literally named `utm_source`, `gclid`, etc. | **Real overlap, order-dependent** | ClickTrail fills an **empty** bare-named field with its **first-touch** value (`:1546`). HandL's `utm_source` cookie appears to be the latest value, since a separate `first_utm_*` exists (E6). That reading is an inference, not documented semantics. If HandL fills the field first (in server-rendered HTML or earlier JS), ClickTrail keeps HandL's value (tested rule). If ClickTrail fills first, whether HandL's JS then overwrites is **unknown**. With `inject_overwrite` on, ClickTrail overwrites HandL. | Plain-name rule tested. Cross-plugin race unknown. |
| WPForms, Elementor, Fluent, Formidable, Ninja (HandL one-click fields) | **Unknown** | The rendered names HandL creates are not publicly documented (E13). ClickTrail's adapters only claim `ct_<key>` markers, but its JS also fills bare `utm_*` names wherever those appear as `name` attributes. | Unknown |
| Link decoration | **Low risk, unverified** | HandL "Append UTM" decorates all links (E14). ClickTrail decoration is off by default, and when on it skips links that already carry any UTM (`:2043`), though it may still add one click ID. Two decorators on the same link is an untested combination. | Runtime-unverified |
| Consent | **Potential policy drift** | Both can follow WP Consent API (E15; ClickTrail spec `specs/030-wp-consent-api-service-consent/`). HandL can also act as the consent tool (E15). If HandL's banner is the CMP, ClickTrail's consent source must be set to WP Consent API, or the two plugins can disagree about consent. | Unknown for this combination |
| Data semantics | **Mapping mismatch** | HandL free fields have no first/last-touch prefix. ClickTrail separates `ft_*` and `lt_*`. A CRM mapping moved from HandL `utm_source` to ClickTrail needs an explicit choice between `ct_lt_source` and `ct_ft_source`. | Documented (E5, E7) |

**Conclusion:** coexistence is feasible on the documented CF7 and Gravity Forms surfaces because the field names do not overlap. The one confirmed overlap is the ClickTrail JS filling **bare** `utm_*` and `gclid` input names. That is safe for values that are already filled (tested), but it is order-dependent for empty fields.

## 5. Non-destructive migration specification (proposal, not implemented)

Invariants for every step:
- Never deactivate HandL, and never change or delete its options, cookies, form fields or entries.
- Never read or import cookie values or other personal data (for example `handl_ip`, E6). Migration covers **configuration and form-field mapping only**.
- No outbound network calls.

1. **Detect** (read-only).
   - HandL counts as present when `get_option('active_plugins')` contains the slug `handl-utm-grabber/`. The slug comes from the wordpress.org URL (E2). The main file name and the V3 slug are unknown, so the check should match the directory prefix only.
   - Also check multisite `active_sitewide_plugins`.
2. **Inspect** (read-only). For each builder ClickTrail supports, list forms that contain HandL-pattern fields:
   - CF7: tags named `*_cf7` (E10).
   - Gravity Forms: hidden fields whose parameter name is one of the E3 keys (E11).
   - Other builders: report "unknown pattern". Do not guess.
   - Reuse the read paths the Conflict Scan already uses (`trait-admin-diagnostics-ajax.php:1128` `check_form_attribution_fields()`).
3. **Explain.** For each form, show which HandL field maps to which proposed ClickTrail field, for example `utm_source_cf7` to `ct_lt_source`, and `utm_campaign` (GF) to `ct_lt_campaign`. Flag where the first-touch or last-touch semantics differ (section 4). Warn about bare `utm_*`-named inputs that ClickTrail's JS will fill (`clicutcl-attribution.js:1544-1551`).
4. **Preview.** Produce a dry-run diff per form listing the `ct_*` fields that would be **added**. HandL fields stay in place, and existing mail or CRM mappings are left as they are.
5. **Explicit approval.**
   - Approval is per form: a `manage_options` check, a nonce, and a confirmation listing the exact fields.
   - Nothing is applied in bulk without a per-form tick.
6. **Idempotent apply.**
   - Add only the missing `ct_<key>` fields through the existing `CLICUTCL\Admin\Form_Field_Connector` builder APIs (`docs/reference/INTEGRATIONS.md:281-291`; Gravity Forms, WPForms Pro, Formidable, Forminator). CF7 has no connector there, so show manual instructions instead.
   - A second run adds nothing.
   - Store a per-form migration record (form ID, fields added, timestamp; no visitor data) in a new non-autoloaded ClickTrail option. Its name would need a DATA-MODEL update.
7. **Validate.**
   - Re-run the Conflict Scan form check (spec `specs/032-conflict-scan-field-rules/`) to confirm the adapter would fill the new fields.
   - Recommend a test submission with `?utm_source=test`, and check `ct_lt_source=test` (the setup wizard pattern, spec 032 US3).
8. **Rollback.** Remove only the `ct_*` fields recorded in step 6, and only while they are unchanged since apply. Then delete the migration record. HandL is never touched, so there is nothing of HandL's to restore.

Out of scope by design:
- copying HandL cookie values into `attribution`
- importing entries
- mapping `handl_ip`
- changing HandL's Append UTM or consent settings

## 6. Smallest safe first step: read-only detection

Add `Setup_Detector::detect_attribution_plugins(): array` in **`includes/admin/class-setup-detector.php`**, following the `detect_call_tracking()` pattern at `:411-440`:
- Scan `active_plugins` for the `handl-utm-grabber/` prefix and return the label `HandL UTM Grabber`.
- Expose it from `run()` (`:42-63`).

Then add one `info` Conflict Scan finding in `includes/admin/traits/trait-admin-diagnostics-ajax.php`, next to the call-tracking finding at `:924-935`. The finding should name the one confirmed overlap: ClickTrail fills empty inputs named `utm_*` / `gclid` with first-touch values. It should point to `ct_*` fields.

This step reads no cookies, writes nothing and changes no runtime behaviour.

Tests:
- A unit test that stubs `get_option('active_plugins')`, following `tests/unit/CmpSourceDetectionTest.php` or `tests/unit/FlyingPressDelayWarningTest.php`, which already exercise `Setup_Detector`.
- A finding assertion in `tests/unit/ConflictScanAjaxTest.php`.

Docs to update (AGENTS.md triggers):
- `docs/reference/INTEGRATIONS.md` (supported surfaces)
- `docs/guides/OPERATIONS-RUNBOOK.md` (diagnostics)

## Open unknowns

- HandL `wp_options` keys (not publicly documented).
- Which E6 cookies the free plugin sets, as opposed to V3.
- Field names produced by HandL's one-click setup for WPForms, Elementor, Fluent, Formidable and Ninja.
- Whether HandL's JS overwrites a field ClickTrail has already filled.
- How the two link decorators interact on the same page.

Settling any of these needs a throwaway-WordPress run (`tools/qa/e2e/`) with both plugins installed.

Memory note: nothing new worth saving was identified. No memory notes existed for this repo.