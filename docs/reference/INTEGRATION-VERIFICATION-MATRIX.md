# ClickTrail integration coverage matrix

> **Provenance:** read-only audit generated 2026-12-11 against `main` @ `95172ec` (before the schema v6 / Conversions
> branch). Line numbers refer to that commit. Findings marked Unverified were not run. Treat this as an input to planning,
> not as release evidence.
> **Changed since:** schema v6 adds `integration` (the adapter platform key) and `intake` to `wp_clicutcl_touch_events`, so the
> "no column for the provider" note in §1 no longer holds for rows written after the upgrade. Runtime evidence for the
> CF7 to touch-events path: `tools/qa/e2e/EVIDENCE-2026-12-11-conversions.md`.


Audit of `the repository` at HEAD `95172ec`, run 2026-12-11. Read-only. Every claim cites `file:line`. A path without a line number names a test file only.

Verification scale: **L0** advertised, **L1** adapter implemented, **L2** automated contract tests, **L3** real plugin installed and tested, **L4** end-to-end attribution evidence. L3 and L4 are given only when a dated `tools/qa/e2e/EVIDENCE-*.md` file names the plugin and its version.

All 19 integrations are advertised at `readme.txt:22`.

## 1. Shared write path into `wp_clicutcl_touch_events`

- `Dispatcher::dispatch()` calls `Touch_Events_Store::record()` first, before the `is_enabled()` and endpoint gates (`includes/server-side/class-dispatcher.php:157-172`). A row is written even when server-side delivery is off.
- The row is skipped when consent does not allow it (`includes/database/class-touch-events-store.php:52-55`, which uses `Dispatcher::consent_allows()`, `class-dispatcher.php:548-576`). It is also skipped when `event_name` is empty (`class-touch-events-store.php:57-60`), while the schema upgrade is incomplete (`:165-167`), or when the table is not ready (`:174-183`).
- The table deduplicates on `UNIQUE (blog_id, event_key)` (`includes/database/class-installer.php:261`), where `event_key = sha256([event_name, event_id])` (`class-touch-events-store.php:91`). The insert uses `ON DUPLICATE KEY UPDATE id = id` (`:193`). A replay with the same name and ID adds no row.
- The table has no column for the provider, form ID or entry ID (`class-installer.php:240-266`, `class-touch-events-store.php:85-108`). A `form_submission` row cannot be traced to its form plugin from this table alone. The provider is in `clicutcl_events.event_data` (`includes/integrations/forms/class-abstract-form-adapter.php:187-201`), joinable on `event_id`.
- `funnel_stage` falls back to `unknown` when the event meta has none (`class-touch-events-store.php:92`). Only events that go through `dispatch_from_v2()` get an inferred stage (`class-dispatcher.php:393-395`, `includes/tracking/class-event-translator-v1-to-v2.php:109-127`): browser intake, webhooks and lifecycle. Server-side `form_submission`, WooCommerce and EDD `purchase`/milestones, and Ultimate Member `sign_up` rows are therefore stored with `funnel_stage = unknown` (inference: `from_form_submission()` at `includes/server-side/class-event.php:376-395` sets no stage, and no integration sets one; a grep of `includes/integrations` for `funnel_stage` finds nothing). **A Conversions screen must filter on `event_name`, not on `funnel_stage`.**
- Queue retries do not re-enter `dispatch()` (`includes/server-side/class-queue.php:466-471`; `changelog.txt:183`), so retries add no rows.
- **Runtime gap:** no `EVIDENCE-*.md` file mentions `touch_events` (a grep of `tools/qa/e2e/` finds none). Contract coverage of the table:
  - `tests/unit/TouchEventsStoreTest.php` covers `build_row()` with synthetic payloads.
  - `tools/qa/touch-events-db.test.php` covers migration and atomic dedupe.
  - The integration tests sampled use a Dispatcher double (`tests/unit/FormSubmissionDedupeTest.php:15-25`, `tests/helpers/edd-doubles.php:9-13`). No test chains adapter to Dispatcher to `Touch_Events_Store`.
  - **Rows written by any integration are therefore not observed at runtime.**

### Shared form path (13 form adapters)

- Every form adapter calls `Abstract_Form_Adapter::log_submission()`. It does three things:
  - returns early without consent (`class-abstract-form-adapter.php:114-116`) or with empty attribution (`:120-122`);
  - writes a `clicutcl_events` row (`:209-215`);
  - calls `Dispatcher::dispatch_form_submission()` (`:224-229`), which builds `event_name = 'form_submission'` and `source = 'server'` (`class-event.php:385-388`).
- The touch row's `event_id` is `form_<32 hex of the dedupe fingerprint>` (`class-abstract-form-adapter.php:126-127`).
- Two dedupe modes (`:362-386`), both behind an atomic `Claim_Lock` (`:139-143`) and a `Dedup_Store` marker (`:147-155`, `:231-233`):
  - **Exact:** an HMAC of `(blog, provider, form_id, entry_id)`.
  - **Best-effort:** when there is no entry ID, an HMAC of the `ct_*` values plus email/phone, with a 10 s bucket.
- An entry ID of `0`, `''` or `false` falls back to best-effort (`:328-336`).
- **A direct visitor with no attribution cookie gets no `form_submission` and no touch row** (`:120-122`).
- Per-platform off switch: `form_capture.<platform>` (`includes/tracking/class-settings.php:74`, `:188-191`). Platform slugs are at `includes/integrations/class-form-integration-manager.php:40-52`.

## 2. Matrix A: detection, capture, setup, visibility, dedupe

| Integration | Adapter file | Detection | Capture hooks | Setup mode | Native record visibility | Dedupe |
|---|---|---|---|---|---|---|
| Contact Form 7 | `includes/integrations/forms/class-cf7-adapter.php` | `class_exists('WPCF7')` `:26-27` | `wpcf7_form_hidden_fields` `:43`, `wpcf7_posted_data` (prio 5) `:46`, `wpcf7_mail_sent` `:49` | Manual tags (`[hidden ct_*]` or mail tags). The lead is logged without tags (`docs/reference/INTEGRATIONS.md:257`) | Mail tags only. No CF7 entry store; IDs only in `clicutcl_events` (`INTEGRATIONS.md:255`) | Best-effort, no entry ID (`:259` passes none) |
| Gravity Forms | `.../class-gravity-forms-adapter.php` | `class_exists('GFForms')` `:85-86` | `gform_entry_meta` `:102`, `gform_field_value` `:103`, `gform_pre_submission`, `gform_entry_created` (entry meta, before notifications), `gform_after_submission` (lead log), `gform_after_update_entry` | Manual fields (parameter name `ct_*`) plus one-click setup (`INTEGRATIONS.md:285`) plus a per-form switch (`class-gf-form-settings-tab.php:41-44`) | GF entry meta columns "ClickTrail: ..." `:130-140`, merge tags (`class-gf-merge-tags.php:70-71`) | Exact, `entry['id']` `:365` |
| WPForms | `.../class-wpforms-adapter.php` | `class_exists('WPForms')` `:24-25` | `wpforms_field_properties` `:46`, `wpforms_process_filter` `:47`, `wpforms_process_complete` `:50` | Manual (CSS class `ct_<key>`). One-click setup for Pro only; Lite has no Hidden field (`INTEGRATIONS.md:287`) | Pro: entry meta. Lite: no entries (`EVIDENCE-2026-10-31.md`, finding F3) | Exact when `entry_id > 0`; on Lite `entry_id = 0`, so best-effort (`:211-216`, `class-abstract-form-adapter.php:335`) |
| Elementor Forms (Pro) | `.../class-elementor-forms-adapter.php` | `ELEMENTOR_PRO_VERSION` or the Forms Module class `:24-25` | `elementor_pro/forms/render/item/hidden` `:46`, `elementor_pro/forms/process` `:47`, `elementor_pro/forms/new_record` `:48` | Manual (hidden field ID `ct_<key>`) | Elementor Submissions see the refreshed field (`INTEGRATIONS.md:260`); IDs not in the entry (`:255`) | Best-effort, no entry ID `:183` |
| Fluent Forms | `.../class-fluent-forms-adapter.php` | `FLUENTFORM` or the Application class `:26-27` | 5.x: `fluentform/form_element_start`, `fluentform/insert_response_data`, `fluentform/submission_inserted` `:74-76`; 4.x underscore names `:68-70` | Automatic hidden fields plus `fluentform_submission_meta`. Native display needs hidden fields named `ct_<key>` (`INTEGRATIONS.md:233-243`, `:259`) | Submission meta. Native entry view only with native hidden fields | Exact, `$entry_id` `:256` |
| Ninja Forms | `.../class-ninja-forms-adapter.php` | `class_exists('Ninja_Forms')` `:41-42` | `ninja_forms_submit_data` `:59`, `ninja_forms_after_submission` `:65`, `nf_react_table_extra_value_keys` `:66` (plus JS on `wp_footer` `:62`) | Automatic (submission extra) | `extra.clicktrail_attribution` in the submission detail UI (`INTEGRATIONS.md:269`) | Entry ID from `resolve_entry_identifier()` `:149-155` |
| Everest Forms | `.../class-everest-forms-adapter.php` | `EVF_VERSION` or the `EverestForms` class `:38-39` | `everest_forms_field_properties_hidden` `:65`, `everest_forms_process_filter` `:66`, `everest_forms_process_complete` `:67` | Manual (Hidden field label or class `ct_<key>`). No one-click setup (`readme.txt:97`) | Rows inserted into `evf_entrymeta`; whether the entry screen lists them is unverified (`INTEGRATIONS.md:262`) | Exact `:255`; best-effort when entries are not stored |
| Formidable | `.../class-formidable-adapter.php` | `class_exists('FrmAppHelper')` `:31-32` | `frm_get_default_value` `:55`, `frm_pre_create_entry` `:56`, `frm_after_create_entry` `:57` | Manual (Field Key `ct_<key>`) plus one-click setup (`INTEGRATIONS.md:288`) | Entry fields plus an `frm_item_metas` row with `field_id` 0 (`INTEGRATIONS.md:263`) | Exact `:291` |
| Forminator | `.../class-forminator-adapter.php` | `FORMINATOR_VERSION` or the `Forminator` class `:52-53` | `forminator_field_hidden_field_value` `:84`, `forminator_prepared_data` `:85`, `forminator_custom_form_submit_field_data` `:86`, `forminator_custom_form_submit_before_set_fields` `:87`, `forminator_after_handle_form` `:88` | Manual (CSS class `ct_<key>`) plus one-click setup (`INTEGRATIONS.md:289`) | Entry fields plus entry meta via `set_fields()` (`INTEGRATIONS.md:264`) | Exact `:349` |
| MetForm | `.../class-metform-adapter.php` | `METFORM_VERSION` or `\MetForm\Plugin` `:66-67` | `metform_before_store_form_data` `:91`, `metform_filter_before_store_form_data` `:92`, `save_post_metform-entry` `:93`, `metform_after_store_form_data` `:94` | Manual (hidden input `ct_<key>`) | Entry form data plus `metform-entry` post meta. The admin email omits the Elementor builder's hidden inputs (`INTEGRATIONS.md:265`) | Exact when Store entries is on, else best-effort `:219` |
| SureForms | `.../class-sureforms-adapter.php` | `defined('SRFM_VER')` `:42-43` | `srfm_before_fields_processing` `:67`, `srfm_form_submit` `:68` | Manual (label `ct_<key>`). The entry `extras` column is written automatically (`INTEGRATIONS.md:266`) | Entry fields plus `extras`. Admin UI display not proven (`EVIDENCE-2026-11-02-sureforms.md:45`) | Exact `:191` |
| JetFormBuilder | `.../class-jetformbuilder-adapter.php` | `JET_FORM_BUILDER_VERSION` or `jet_form_builder()` `:49-50` | `jet-form-builder/form-handler/before-send` `:79`, `.../form-record/save-record-action` `:80`, `.../form-handler/after-send` `:81` | Manual (field name `ct_<key>`) | Save Form Record holds the field values; IDs not in the record (`INTEGRATIONS.md:255`) | Record ID when Save Form Record runs, else best-effort `:240`, `INTEGRATIONS.md:225` |
| Kadence Blocks Forms | `.../class-kadence-forms-adapter.php` | `KADENCE_BLOCKS_VERSION` or `KB_Ajax_Advanced_Form` `:41-42` | `kadence_blocks_advanced_form_processed_fields` `:65`, `kadence_blocks_advanced_form_submission` `:66` | Manual (Advanced Form field name `ct_<key>`) | Email only. The free plugin stores no entries (`INTEGRATIONS.md:268`) | Best-effort, no entry ID `:178` |
| WooCommerce | `includes/integrations/class-woocommerce.php` | `class_exists('WooCommerce')` `includes/class-clicutcl-core.php:201-204` | `woocommerce_checkout_create_order` `:84`, `woocommerce_store_api_checkout_order_processed` `:85`, `woocommerce_thankyou` `:86`, `woocommerce_payment_complete` `:87`, `woocommerce_order_status_changed` `:88`, `..._status_refunded` `:89`, `woocommerce_order_refunded` `:90`, `..._status_cancelled` `:91`, `woocommerce_after_order_notes` `:94` | Automatic | Order meta, a source column and a meta box (`includes/admin/class-clicutcl-woocommerce-admin.php:26-32`) | Lock `clicutcl_purchase_lock_<id>` `:48` plus the `_clicutcl_tracking_sent` channel marker; milestone markers `_clicutcl_woo_milestone_sent_<event>` `:38`, `:1143-1158`; `order_refund` keyed per refund ID `:807` |
| Easy Digital Downloads | `includes/integrations/class-edd.php` | `class_exists('Easy_Digital_Downloads')` on `plugins_loaded` (`clicutcl.php:253-254`, `class-edd.php:74`) | `edd_built_order` `:78`, `edd_order_receipt_before_table` `:79`, `edd_update_payment_status` `:81` | Automatic | Order meta only. No admin display hook was found in `class-edd.php`; export via the privacy exporter | Lock `clicutcl_edd_purchase_lock_<id>` `:49` plus the `_clicutcl_tracking_sent` marker `:44` |
| Ultimate Member | `includes/integrations/class-ultimate-member.php` | `UM_VERSION` and `UM()` `:76`, booted at `class-clicutcl-core.php:206-208` | `um_submit_form_register` `:97`, `um_registration_complete` `:100` | Automatic | User meta `_clicutcl_*`. No profile display hook found | Lock `clicutcl_um_signup_lock_<id>` `:46` plus the `_clicutcl_um_signup_sent` marker `:41`, `:160-176` |
| Calendly | `includes/tracking/webhooks/class-calendlywebhookadapter.php` | Provider key via `provider_adapter()` (`includes/api/class-tracking-controller.php:1050-1056`) | `POST /clicutcl/v2/webhooks/calendly` (`class-tracking-controller.php:801-905`) plus browser link decoration (`INTEGRATIONS.md:842-870`) | Webhook (signed, provider enabled) plus `calendly.com` as an allowed domain | Booking in Calendly; ClickTrail keeps only the touch row and delivery (no `clicutcl_events` write in this path) | Event ID `cal_md5(uri)` `:136`; `Dedup_Store` `webhook_calendly` (controller `:863`, `:891-893`) |
| HubSpot | `includes/tracking/webhooks/class-hubspotwebhookadapter.php` plus `assets/js/clicutcl-events.js` | Webhook route; browser listens for `hs-form-event:*` (`clicutcl-events.js:4-8`) | `POST /clicutcl/v2/webhooks/hubspot` (batched, controller `:810-812`); browser `pushHubSpotLead()` `clicutcl-events.js:2464-2475` | Webhook (app subscription, v3 signature; `INTEGRATIONS.md:813-840`); browser capture automatic | In HubSpot; ClickTrail keeps the touch row only | Event ID `hs_md5(...)` `:178`; browser `hsform_<conversionId>` once per page |
| Typeform | `includes/tracking/webhooks/class-typeformwebhookadapter.php` | Webhook route | `POST /clicutcl/v2/webhooks/typeform`; `supports()` needs `event_id` or `form_response` `:36-37` | Webhook | In Typeform; ClickTrail keeps the touch row only | Event ID `tf_md5(token)` `:54` |

## 3. Matrix B: Dispatcher path, `event_name`, tests, evidence, level

"Via Dispatcher" means the conversion reaches `Dispatcher::dispatch()` and so `Touch_Events_Store::record()`.

| Integration | Via Dispatcher? (call site) | `event_name` in the touch table | Unit / QA tests | Runtime evidence (newest wins) | Level |
|---|---|---|---|---|---|
| Contact Form 7 | Yes: `class-abstract-form-adapter.php:224` (from `class-cf7-adapter.php:259`) | `form_submission`. Also a browser `lead` when delivery is enabled (see section 4) | `CF7PostedDataRefreshTest.php`, `CF7SubmissionOutcomeTest.php`, `FormSubmissionDedupeTest.php`, `SourceSummaryFieldTest.php`, `tools/qa/form-lead-dedupe.test.js` | `EVIDENCE-2026-10-31.md` (CF7 6.2.2, WP 7.1). Newer: `EVIDENCE-2026-11-02-formidable.md:27` records a concurrent-REST double submit giving 2 rows and 1 dispatch | **L4** (CF7 6.2.2; touch row not observed) |
| Gravity Forms | Yes, `:224` (from `:365`) | `form_submission` | `GravityFormsSubmissionRefreshTest.php`, `FormEntryIdsTest.php`, `FormCaptureIdentityPolicyTest.php`, `FormFieldConnectorTest.php` | None. "not attempted" (`EVIDENCE-2026-10-31.md:114`) | **L2** |
| WPForms | Yes, `:224` (from `:216`) | `form_submission` | `WPFormsFieldRefreshTest.php`, `FormEntryIdsTest.php`, `FormFieldConnectorTest.php` | `EVIDENCE-2026-10-31.md` (WPForms **Lite** 2.0.3.1). Pro not run (`:116`) | **L4 for Lite 2.0.3.1**, L2 for Pro |
| Elementor Forms (Pro) | Yes, `:224` (from `:183`) | `form_submission` | `ElementorFormsSubmissionRefreshTest.php`, `FormEntryIdsTest.php` | None. Not attempted (`EVIDENCE-2026-10-31.md:114`) | **L2** |
| Fluent Forms | Yes, `:224` (from `:256`) | `form_submission` | `FluentFormsAdapterTest.php`, `FluentFormsSubmissionRefreshTest.php`, `FormSubmissionDedupeTest.php`, `FormEntryIdsTest.php` | `EVIDENCE-2026-10-31.md` (Fluent Forms 6.2.16 free) | **L4** (6.2.16) |
| Ninja Forms | Yes, `:224` (from `:149`) | `form_submission` | `NinjaFormsSourceSummaryTest.php`, `FormEntryIdsTest.php` | None. Not attempted (`EVIDENCE-2026-10-31.md:114`) | **L2** |
| Everest Forms | Yes, `:224` (from `:255`) | `form_submission` | `EverestFormsAdapterTest.php` | None ("no runtime run yet", `INTEGRATIONS.md:203`) | **L2** |
| Formidable | Yes, `:224` (from `:291`) | `form_submission` | `FormidableSubmissionRefreshTest.php`, `FormFieldConnectorTest.php` | `EVIDENCE-2026-11-02-formidable.md` (Formidable 7.0 free) | **L4** (7.0) |
| Forminator | Yes, `:224` (from `:349`) | `form_submission` | `ForminatorAdapterTest.php`, `ConflictScanFormFieldsTest.php`, `FormFieldConnectorTest.php` | `EVIDENCE-2026-11-02-forminator.md` (Forminator 1.58.4 free) | **L4** (1.58.4) |
| MetForm | Yes, `:224` (from `:219`) | `form_submission` | `MetFormSubmissionRefreshTest.php` | Dated section "2026-11-02: MetForm" in `EVIDENCE-2026-10-31.md:194-212` (MetForm 4.3.4, Elementor 4.3.5) | **L4** (4.3.4) |
| SureForms | Yes, `:224` (from `:191`) | `form_submission` | `SureFormsSubmissionRefreshTest.php` | `EVIDENCE-2026-11-02-sureforms.md` (SureForms 2.13.0 free) | **L4** (2.13.0) |
| JetFormBuilder | Yes, `:224` (from `:240`) | `form_submission` | `JetFormBuilderAdapterTest.php` | None ("never run against a live install", `INTEGRATIONS.md:208`) | **L2** |
| Kadence Blocks Forms | Yes, `:224` (from `:178`) | `form_submission` | `KadenceFormsAdapterTest.php` | None (`INTEGRATIONS.md:209`) | **L2** |
| WooCommerce | Yes: `dispatch_order_payload()` calls `Dispatcher::dispatch_commerce_event()` (`class-woocommerce.php:993-1022`). Skipped before the Dispatcher when consent is denied (`:1000-1003`) | `purchase` (`event_id` `purchase_<order_id>`, `:862`); `order_paid`, `order_refunded`, `order_cancelled` (`<name>_<order_id>`, `:1061-1062`); `order_refund` (`order_refund_<order>_<refund>`, `:806-807`) | `WooCommercePurchaseDispatchLockTest.php`, `WooCommerceConsentBoundaryTest.php`, `WooCommerceOrderConsentSourceTest.php`, `WooCommerceDataLayerContractTest.php`, `PaymentReturnAttributionTest.php`, `PurchaseTriggerSettingsTest.php`, `WooOrderPrivacyTest.php`, `WooReadinessAnalyzerTest.php`, `tools/qa/thank-you-semantics.test.js`, `tools/qa/payment-referrer.test.js` | No dated EVIDENCE file. The `woo-privacy-ci.sh` harness (WooCommerce 11.2.2, wp-cli, no browser) is described only in `tools/qa/e2e/README.md:126-135` | **L2** |
| Easy Digital Downloads | Yes: `Dispatcher::dispatch_commerce_event()` at `class-edd.php:200` (receipt) and `:338` (locked/paid path) | `purchase` (`event_id` `purchase_edd_<order_id>`, `:651-652`) | `EddIntegrationTest.php` (`:315`, `:329`, `:624`), `EddOrderPrivacyTest.php`, `PurchaseTriggerSettingsTest.php`, `tools/qa/thank-you-semantics.test.js` | `EVIDENCE-2026-11-02-edd.md` (EDD 3.7.3, Store gateway only) | **L4** (3.7.3, Store gateway) |
| Ultimate Member | Yes: `Dispatcher::dispatch()` `class-ultimate-member.php:172` | `sign_up` (`event_id` `um_registration_<user_id>`, `:237-238`) | `UltimateMemberRegistrationTest.php` (`:197-198`), `UserRegistrationPrivacyTest.php`, `EventsLoggerCookieHeadersTest.php` | `EVIDENCE-2026-11-02-ultimate-member.md` (UM 2.14.1 free) | **L4** (2.14.1) |
| Calendly | Yes: `Dispatcher::dispatch_from_v2()` `class-tracking-controller.php:872` | `book_appointment` for `invitee.created` (`:92-93`, `:135`). Other named events are ignored (`:48-49`). `lead` only when the payload has no `event` key (inference from `:48-49`, `:93`) | `CalendlyWebhookTest.php` (`:100`, `:115`), `RestAuthPermissionsTest.php`, `tools/qa/cmp-transition.test.js` | No dated EVIDENCE file. `webhook.py` replay is described in `tools/qa/e2e/README.md:3`, `:15`, `:106-107`; a live booking is unverified (`INTEGRATIONS.md:869-870`) | **L2** |
| HubSpot | Webhook: yes, `:872`. Browser embed: only through `/events/batch` to `dispatch_from_v2()` (`:424`) when delivery is enabled | Webhook: `lead` (`contact.creation`) or `qualified_lead` (lifecycle MQL/SQL) (`:165`). Browser: `lead` | `HubSpotWebhookTest.php` (`:46-53`), `RestAuthPermissionsTest.php`, `tools/qa/hubspot-form-capture.test.js`, `tools/qa/form-lead-dedupe.test.js` | None. Embedded forms: "Node VM contract test only" (`INTEGRATIONS.md:7`, `:765-766`) | **L2** |
| Typeform | Yes, `:872` | `lead` (`:53`) | Signature and permission only: `BoundarySecurityTest.php:88-94`, `RestAuthPermissionsTest.php:548-574`. No test references `TypeformWebhookAdapter` or its `map_to_canonical()` | None | **L1** (mapping); L2 for signature/auth only |

## 4. Points for a Conversions screen that reads `wp_clicutcl_touch_events`

1. **Conversion `event_name` values these integrations write:**
   - `form_submission` (all 13 form adapters)
   - `purchase` (WooCommerce, EDD)
   - `order_paid`, `order_refunded`, `order_cancelled`, `order_refund` (WooCommerce)
   - `sign_up` (Ultimate Member)
   - `book_appointment` (Calendly)
   - `lead`, `qualified_lead` (HubSpot, Typeform; browser `lead`)

   The lifecycle route can also write `lead`, `book_appointment`, `qualified_lead` and `client_won` (`class-tracking-controller.php:93-98`, `:981`).
2. **Double counting risk for forms.** The browser `lead` is sent to `/clicutcl/v2/events/batch` (`assets/js/clicutcl-events.js:128`, `:172-190`). This happens only when browser transport is on, which requires `Dispatcher::is_enabled()` (`includes/tracking/class-settings.php:398-407`). The ingest calls `dispatch_from_v2()` (`class-tracking-controller.php:389-424`). The CF7 browser `lead` (`clicutcl-events.js:917`) and the server `form_submission` for the same submit have different event IDs, so both rows are stored. HubSpot browser `lead` and webhook `lead` never deduplicate either (`INTEGRATIONS.md:836-839`).
3. **WooCommerce double rows per order.** In `thankyou` mode the thank-you page dispatches `purchase` and the paid hooks dispatch `order_paid` (`INTEGRATIONS.md:430`; `class-woocommerce.php:714-722`). These are two bottom-of-funnel rows with different names. In legacy `thankyou` mode a `failed` order can still dispatch `purchase` (`INTEGRATIONS.md:430`).
4. **Order ID collisions.** `order_id` is mapped for WooCommerce and EDD alike (`class-touch-events-store.php:73-78`; `class-event.php:494-497`) with no platform column. The two sources can only be told apart by the `event_id` prefix (`purchase_` vs `purchase_edd_`).
5. **Webhook rows when consent is required.** By source reading only (not test-verified), HubSpot and Typeform events carry no consent of their own. The translator falls back to the cookie-less request state (`class-event-translator-v1-to-v2.php:59-63`, `includes/server-side/class-consent.php:26-39`), so `consent_allows()` falls through to `Consent::marketing_allowed()` (`class-dispatcher.php:557-576`). With consent required these rows are likely skipped. Calendly rows need a `c=1` stamp (`class-calendlywebhookadapter.php:111-120`).
6. **Webhook rows have no attribution.** HubSpot and Typeform rows carry no attribution, so the touch columns are NULL (`class-hubspotwebhookadapter.php:175-190`, `class-typeformwebhookadapter.php:51-66`). Calendly carries only `lt_*` UTMs and one click ID (`:99-121`).
7. **Webhook dedupe without delivery.** `Dedup_Store` for webhooks is marked only when delivery succeeds (`class-tracking-controller.php:891-893`). With delivery off, a provider retry is not caught there, but the table's unique key still collapses it. If the provider ID is missing, the event ID falls back to a random UUID (`class-calendlywebhookadapter.php:136`, `class-hubspotwebhookadapter.php:178`, `class-typeformwebhookadapter.php:54`) and no dedupe applies.
8. **Ultimate Member browser copy.** The core browser `sign_up` gets the same `um_registration_<id>` while a UM submit is in flight (`INTEGRATIONS.md:609`). If it reaches intake, the unique key collapses it with the server row.
9. **Funnel stage.** `form_submission`, `purchase`, `order_*` and `sign_up` rows are stored with `funnel_stage = unknown` (section 1).

## 5. Known limitations (from `docs/reference/INTEGRATIONS.md`)

- **All forms:** the six-case runtime manifests stay `runtime_unverified` (`:370-380`). `ct_channel` and `ct_source_summary` have not been seen in a stored entry (`:338-341`). One-click setup has no live builder run (`:291`).
- **CF7:** dedupe is best-effort with a 10 to 20 s window (`:254`). Success means CF7 reported success, not that the mail was delivered (`:256`). The newest evidence records a concurrent double-submit race (`EVIDENCE-2026-11-02-formidable.md:27`).
- **Gravity Forms:** no live run (`:258`). The one-click API is not verified against its source (`:285`).
- **WPForms:** the Lite Hidden field does not render, Lite keeps no entry meta, and Pro was not read or run (`:261`, `:286-287`).
- **Elementor Pro:** best-effort dedupe, and the browser runtime cannot fill its fields (`:260`).
- **Fluent Forms:** auto-added inputs are dropped unless matching native hidden fields exist, and older entries are not backfilled (`:233-243`, `:259`).
- **Ninja Forms:** no email merge tag for the derived fields (`:313`).
- **Everest Forms:** whether the entry screen lists the `ct_*` rows is unverified. A cookie value matching a smart tag is resolved by Everest (`:262`).
- **Formidable:** finishing a saved draft and front-end edits are not covered. Pro was not exercised (`:205`, `:263`).
- **Forminator:** a Stripe checkout response neither logs nor writes meta. Non-AJAX forms, Pro fields and pending payments are unverified (`:264`).
- **MetForm:** Pro integrations see the raw posted values, and the Elementor builder's email omits the hidden inputs (`:221`, `:265`).
- **SureForms:** the Pro Hidden field and other versions were not run (`:266`).
- **JetFormBuilder:** Repeater fields are not handled. The reload path and payment forms were not run. Render-time fill can leak through a cache (`:225`, `:229`, `:267`).
- **Kadence Blocks Forms:** only the Advanced Form block is supported, there are no entries, and Pro was not checked (`:227`, `:268`).
- **WooCommerce:**
  - browser checkout, provider delivery, live dedupe concurrency and queue behavior are unproven (`:400-402`);
  - a custom block confirmation template drops the browser purchase (`:436`);
  - hosted payment pages cannot be decorated (`:973+`).
- **EDD:**
  - only the Store gateway was run; Stripe, PayPal, Square and the block receipt were not (`:552`);
  - there are no refunds, no milestones beyond the paid `purchase`, no Diagnostics trace and no cookie fallback (`:584`);
  - the paid-mode hook has not been run in the harness (`INTEGRATIONS.md`, EDD section).
- **Ultimate Member:** other registration paths get no attribution. Evidence covers one version (`:611`, `:613`).
- **Calendly:** the `salesforce_uuid` length limit and a live booking are unverified (`:869-870`).
- **HubSpot:**
  - workflow "Send a webhook" actions are not supported (`:833`);
  - browser and webhook leads do not deduplicate against each other (`:836`);
  - embedded capture is runtime-unverified, and hidden-field write is not implemented (`:765-793`).
- **Typeform:** no timestamp, so replay protection relies on the signature replay cache and event-ID dedupe (`:808-809`). There is no mapping test (section 3).

## 6. Doc drift observed

- `docs/reference/integration-capabilities.json` marks every form source, WooCommerce, EDD and UM as `source_connector_runtime_unverified` (`:502`-`:890`). That is the case even where dated EVIDENCE files exist. It follows the rule that all six manifest cases must be verified (`INTEGRATIONS.md:376-380`), so it is consistent with that rule but not with the L3/L4 levels above.
- `readme.txt:80` says only JetFormBuilder and Kadence are "not yet tested on a live site". Per the evidence files, Gravity Forms, Elementor Pro, Ninja Forms and Everest Forms are also untested live (`EVIDENCE-2026-10-31.md:114`; `INTEGRATIONS.md:203`).
- All runtime evidence predates the current release 1.15.0. It ran on 1.11.2, `main` 2d8ed4a and 1.12.0 feature branches (headers of each EVIDENCE file).

Memory: none used; no memory notes bear on this task. Nothing new worth saving.
