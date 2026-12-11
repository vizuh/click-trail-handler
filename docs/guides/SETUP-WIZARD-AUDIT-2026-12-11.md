## Setup wizard audit (ClickTrail)

> **Provenance:** read-only audit generated 2026-12-11 against `main` @ `95172ec` (before the schema v6 / Conversions
> branch). Line numbers refer to that commit. Findings marked Unverified were not run. Treat this as an input to planning,
> not as release evidence.
> **Changed since:** the top three fixes are implemented on this branch (save happens before success is shown; completion
> links to the Conversions screen with a one-time notice; a form-field tip lists detected builders that need fields).
> Step 2 answers are still not used (open item).


Scope: `includes/admin/class-setup-wizard.php`, `assets/js/wizard.js`, `assets/css/wizard.css`, `includes/admin/class-setup-detector.php`, and how they relate to `includes/admin/class-form-field-connector.php`. This was a read-only audit. No repo files were changed.

Status labels used below:
- **Tested**: implemented and covered by the named test.
- **Unverified**: implemented, but no test or E2E evidence found.
- **Doc-only**: documented but not implemented.
- **Missing**: not present.

### 1. Entry and lifecycle

| Item | Behaviour | Status |
|---|---|---|
| Activation redirect | The activation hook sets transient `clicutcl_activation_redirect` for 30s (`clicutcl.php:156`). The code comment says "new installs only" (`clicutcl.php:154`), but the hook sets it on every activation. `maybe_redirect_on_activation()` deletes it, skips AJAX and network admin, and skips if `clicutcl_setup_complete` is set (`class-setup-wizard.php:108-121`). | Unverified |
| Hidden page | Slug `clicutcl-setup` is registered with a `null` parent (`class-setup-wizard.php:73-82`). | Unverified |
| Fallback link | A "Setup Wizard" link is added to the plugins list (`class-setup-wizard.php:62-65, 90-98`). | Unverified |
| "Skip setup" | Links to `clicutcl-settings` (`class-setup-wizard.php:231-233`). It saves nothing and does not set `clicutcl_setup_complete`. | Unverified |
| Option cleanup | `clicutcl_mode` and `clicutcl_setup_complete` are listed for cleanup (`includes/database/class-installer.php:91-92`). | Tested: `tests/unit/UninstallCompletenessTest.php:362`, `tests/unit/PurchaseTriggerSettingsTest.php:129-132`, `tests/unit/CookieScopeSettingsTest.php:193-196` |
| Wizard render, navigation or save | No test or E2E script covers these. Searching `tests/` and `tools/qa/e2e/` for "wizard" finds only option-name lists and an unrelated Formidable note at `tools/qa/e2e/README.md:68`. | Missing tests |

### 2. Steps and the decisions each one asks

The step indicator labels are "What are you tracking?", "Ad platforms" and "You're set up" (`class-setup-wizard.php:256-260`).

**Step 1: "What are you tracking?"** (`render_step_1`, `class-setup-wizard.php:287-466`)
- **Subtitle.** It changes with what was detected: forms and WooCommerce, forms only, WooCommerce, EDD, or none (`:299-317`).
- **Checklist (read-only).**
  - Always shows "UTM & click ID capture" and "First-touch & last-touch attribution" as Auto (`:323-333`).
  - Shows every supported form plugin as Detected or Not found (`:335-357`). That is 13 rows (`class-setup-detector.php:81-149`), so most admins see a long list of "Not found".
  - Shows WooCommerce, EDD, Ultimate Member, the first detected CMP and the first caching tool when present (`:359-413`).
- **Decision 1: GA4 Measurement ID.** Text field marked optional, placeholder `G-XXXXXXXXXX` (`:417-435`).
  - Checked client-side by `validateGa4()` (`wizard.js:65-78`).
  - Checked server-side by `/^G-[A-Z0-9]+$/i` (`class-setup-wizard.php:153-156`).
  - The wizard accepts only one ID. The settings key accepts a comma-separated list (`docs/guides/SETTINGS-AND-ADMIN.md:211`).
- **Decision 2: "I run paid ads (Google Ads or Meta Ads)" checkbox** (`:437-448`). It only controls whether Step 2 is shown (`wizard.js:105-119`).

**Step 2: "Where are your leads coming from?"** (`render_step_2`, `class-setup-wizard.php:476-538`)
- Two toggles, both checked by default: `run_google_ads` (`:490-504`) and `run_meta_ads` (`:506-520`).
- **These decisions are never saved.** `handle_save()` (`:132-164`) never reads `run_paid_ads`, `run_google_ads` or `run_meta_ads`, and a repo-wide search finds no other reader.
- The copy says "Confirm which platforms you use so we can surface them in your form entries" (`:485`). Nothing does that. **Doc-only: the UI promises this, but it is not implemented.**

**Step 3: "You're set up"** (`render_step_3`, `class-setup-wizard.php:546-625`)
- **Summary line.** Built server-side (`:547-570`): UTM tracking ON; active forms; WooCommerce and EDD ON; purchase trigger wording (`:563-567`, documented at `docs/guides/SETTINGS-AND-ADMIN.md:416`); Ultimate Member ON. A GA4 line is added client-side (`wizard.js:43-57`).
- **The success icon and "ClickTrail is tracking your visitors" text appear before anything is saved** (`:575-584`). The save happens only on submit.
- **"Quick test" tip** (`:596-603`): add `?utm_source=test` to the URL, submit a form, and look for `ct_lt_source=test` in the entry.
- **Primary button.** "View my tracking dashboard" submits the form (`:612-615`).
- **"I want more control → Switch to Advanced Mode"** (`:618-622`). This is a plain link to `clicutcl-settings`. It does not submit, so nothing from the wizard is saved. It also does not change any mode option.

### 3. What saving does (`handle_save`, `class-setup-wizard.php:132-164`)

- Checks the nonce, then the `manage_options` capability (`:133-141`).
- Forces `enable_attribution`, `enable_js_injection` and `inject_mutation_observer` to 1 in `clicutcl_attribution_settings` (`:144-150`).
- Writes `ga4_measurement_id` only if the value is valid (`:153-156`).
- Sets `clicutcl_mode = 'easy'` (`:159`). Nothing else in `includes/` or `assets/` reads `clicutcl_mode` or the value `'easy'` (searched), so the option has no effect.
- Sets `clicutcl_setup_complete = time()` (`:160`).
- **Final redirect:** `admin.php?page=clicutcl-settings&clicutcl_wizard=done` (`:162`). No PHP or JS file reads the `clicutcl_wizard` query arg (searched `includes/` and `assets/`), so the settings page shows **no success notice**. Status: missing.

### 4. Technical jargon a normal admin sees

- "GA4 Measurement ID", the `G-XXXXXXXXXX` placeholder, and "Needed for GA4 event forwarding" (`class-setup-wizard.php:419, 427, 433`).
- "UTM & click ID capture" (`:325`). "First-touch & last-touch attribution" (`:331`).
- "GCLID and auto-tag parameters" (`:502`). "FBCLID" (`:518`).
- "consent integration" (`:390`). "compatibility (client-side fallback)" (`:406`).
- Raw identifiers `?utm_source=test` and `ct_lt_source=test` (`:599, :601`). The `ct_*` naming comes from the field connector (`class-form-field-connector.php:3`).
- The summary uses "UTM tracking: ON" (`:547`).
- The JS summary prefix `'GA4: '` is hard-coded and not translatable (`wizard.js:52`).
- No GTM or sGTM terms appear in the wizard. A different "sGTM setup wizard" lives in Settings (`assets/js/admin-settings-app.js:1161-1164`). That is a naming collision risk, not jargon in this wizard.

### 5. Steps that could be optional or removed

- **Step 2 as a whole.** Its answers are discarded (see section 2), so it adds a click and gives no effect.
- **The "I run paid ads" checkbox.** It only gates Step 2 (`wizard.js:110-118`).
- **The 13-row form plugin checklist.** It could show only detected plugins. `Setup_Detector::active_form_labels()` already exists (`class-setup-detector.php:156-166`).
- **The GA4 field.** It is already marked optional (`class-setup-wizard.php:420`). It could move behind a "Using Google Analytics?" disclosure.

### 6. Form plugin detection and one-click field setup

- **Detection is implemented** for 13 builders (`class-setup-detector.php:81-149`). No unit test for `detect_forms()` was found. Status: Unverified.
- **One-click field setup is NOT offered in the wizard.** Status: missing.
  - `Form_Field_Connector` supports `gravity`, `wpforms`, `formidable` and `forminator` (`class-form-field-connector.php:59`).
  - It is exposed only through AJAX `clicutcl_list_form_connections` and `clicutcl_connect_form_fields` (`includes/admin/class-admin.php:77-78`, `includes/admin/traits/trait-admin-diagnostics-ajax.php:405-441`).
  - Those are used only by the Settings app (`assets/js/admin-settings-app.js:696-723`).
  - Settings card `forms-field-setup` is documented at `docs/guides/SETTINGS-AND-ADMIN.md:107`. The connector and AJAX guard are tested in `tests/unit/FormFieldConnectorTest.php` (e.g. `:166-406`).
- **The Step 3 "Quick test" tip is misleading for these four builders.** Per the connector header (`class-form-field-connector.php:5-6`), these builders carry attribution into an entry only when the form has `ct_*` fields. After the wizard, a Gravity Forms, WPForms, Formidable or Forminator form will have no `ct_lt_source` in its entry until Connect is run.
- **Keys do not match.** Detector keys (`gf`, `wpforms`, `formidable`, `forminator`, at `class-setup-detector.php:90-122`) differ from connector builder keys (`gravity`, ...). Any wizard integration needs a mapping.

### 7. Consent configuration

- **Detected, but not configured or explained.**
  - `Setup_Detector::detect_cmp()` is implemented (`class-setup-detector.php:311-381`). Tested: `tests/unit/CmpSourceDetectionTest.php:58-92`.
  - The wizard shows only the first detected CMP as "Detected" (`class-setup-wizard.php:383-397`).
  - `suggested_cmp_source()` (`class-setup-detector.php:391-397`) says it exists "so the wizard can auto-select it" (`:386-387`). The wizard never calls it and `handle_save()` never writes `clicutcl_consent_mode`. **Doc-only: the code comment describes behaviour that is not implemented.**
- Consent mode stays at its default: `enabled => false`, `mode => strict`, `cmp_source => auto` (`includes/Modules/consent-mode/class-consent-mode-settings.php:69-77`).
- No wizard copy explains what consent does to capture. In Settings, consent lives under Delivery → Privacy & consent (`docs/guides/SETTINGS-AND-ADMIN.md:45, 221-225`).

### 8. Success feedback and test conversion

- **Wizard success screen.** Shown before saving (`class-setup-wizard.php:575-584`). Status: Unverified.
- **After saving.** No success notice, because `clicutcl_wizard=done` is never read (see section 3). Status: missing.
- **"Send a test conversion" step.** None exists. The only aid is the manual "Quick test" text (`:596-603`). The wizard makes no AJAX or REST call (`wizard.js` has no network code, `wizard.js:1-176`). Status: missing.

### 9. Minor UI notes (Unverified)

- When Step 2 is skipped, the indicator still marks step 2 as `is-complete`, because `stepNum < n` (`wizard.js:34-35`).
- Step-2 rows are labels with an extra `aria-label` on the input (`class-setup-wizard.php:497, 513`). This is acceptable, but the visible text is already the label.

---

## Proposed improvements (max 6, ranked by impact; all small and low-risk)

1. **Point the final step to the new Conversions page and show a success notice.**
   - In `Setup_Wizard::handle_save()` (`class-setup-wizard.php:162`), change the redirect to `admin.php?page=clicutcl-conversions&clicutcl_wizard=done`, the Conversions list of recent attributed conversions now being added.
   - In the page that owns `clicutcl-conversions`, read `clicutcl_wizard=done` and render a one-time "Setup saved. New conversions will appear here." notice. This also fixes the currently unread query arg.
   - Rename the button in `render_step_3()` (`:613`) from "View my tracking dashboard" to "See my conversions".
   - Fall back to `clicutcl-settings` if the Conversions page is not registered.
   - Add a unit test asserting the redirect URL.

2. **Offer the existing one-click field setup for detected builders.**
   - In `Setup_Wizard::render_step_3()`, when `Setup_Detector::detect_forms()` reports `gf`, `wpforms`, `formidable` or `forminator` as active, add a short line: "Your forms need ClickTrail fields to store attribution." Link it to `admin.php?page=clicutcl-settings&tab=forms#forms-field-setup`. That target is already documented at `docs/guides/SETTINGS-AND-ADMIN.md:107`.
   - Linking avoids new AJAX and nonce wiring in the wizard. It reuses the per-form Connect, which is tested in `tests/unit/FormFieldConnectorTest.php`.
   - Map detector key `gf` to connector key `gravity`.

3. **Make the "Quick test" tip accurate and plain-language.**
   - In `render_step_3()` (`:596-603`), replace the `ct_lt_source=test` instruction with: "Open your site with `?utm_source=test` added to the address, submit a form, then check that the conversion appears on the Conversions page."
   - Mention that Gravity Forms, WPForms, Formidable and Forminator need their fields connected first (item 2).

4. **Remove or wire up Step 2.** The lowest-risk option is to remove it:
   - Delete `render_step_2()` and the paid-ads checkbox in `render_step_1()` (`:437-448`).
   - Drop step 2 from `render_step_indicator()` (`:256-260`).
   - Simplify the `next` and `back-smart` handling in `wizard.js` `init()` (`:101-137`).
   - This removes a step whose answers `handle_save()` discards and copy that promises unimplemented behaviour (`:485`).

5. **Explain consent and preselect the detected CMP, without enabling consent mode.**
   - In `render_step_1()`, when `$env['cmp']` is non-empty, add one sentence under the CMP row (`:383-397`): "ClickTrail will wait for your cookie banner before storing attribution once you turn on consent in Settings → Delivery → Privacy & consent." Link it to that tab.
   - Optionally, in `handle_save()`, write only `cmp_source = Setup_Detector::suggested_cmp_source()` into `clicutcl_consent_mode`. Leave `enabled` untouched so behaviour does not change.
   - Update `docs/guides/SETTINGS-AND-ADMIN.md` per the AGENTS.md trigger.

6. **Reduce jargon and checklist noise in Step 1.**
   - In `render_step_1()`, loop only over active forms (`:335-357`), using `Setup_Detector::active_form_labels()` or a filter on `$env['forms']`.
   - Relabel "UTM & click ID capture" as "Where each visitor came from (ads, campaigns, links)".
   - Change the GA4 help text (`:433`) to "Only if you use Google Analytics. Find it in GA4 Admin → Data streams."
   - Make the `'GA4: '` prefix in `wizard.js` `updateSummaryGa4()` (`:52`) translatable, for example via `wp_localize_script` in `Setup_Wizard::enqueue_assets()` (`:194-200`).
   - Separately, set `clicutcl_setup_complete` (or delete the transient) when "Skip setup" is used, so the skip is remembered. That is `:231-233`, which would need a nonce'd handler, so it has slightly more scope.

Docs to update with any of these (per AGENTS.md "Admin or settings changes"): `docs/guides/SETTINGS-AND-ADMIN.md`, plus readme copy if user-facing.

Memory: none consulted beyond the empty snapshot; no memory facts used.