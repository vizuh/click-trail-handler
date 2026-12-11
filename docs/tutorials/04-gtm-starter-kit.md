# GTM starter kit

Use this tutorial to import ClickTrail's checked-in GTM container export and
verify its WordPress and JavaScript event paths with synthetic data. It proves
container wiring only. It does not prove provider acceptance, credentials,
consent-law compliance, or destination delivery.

## Before you start

- Confirm you own or administer the destination GTM container.
- Decide which consent source is authoritative before publishing.
- Do not configure GTM injection in ClickTrail if the site already injects GTM.
- When ClickTrail injects GTM with consent mode enabled, the consent default
  snippet prints before the GTM bootstrap in `wp_head` (fixed hook priorities,
  #147), so Google tags start from the configured default, not `NOT_SET`.
- Keep this first import in a new GTM workspace or a reviewed merge.

## Import and configure

1. Open `assets/gtm-starter-kit.json` in this repository.
2. In GTM, choose **Admin → Import Container** and select the JSON file.
3. Import into a new workspace or merge after reviewing every overwrite.
4. In the `Setup` folder, replace the placeholder values for GA4, Google Ads,
   Meta Pixel, the optional sGTM endpoint, and the thank-you page path.
5. Review triggers and tags. Do not publish yet.

The export expects ClickTrail data-layer events to include a top-level `event`
key. It uses `event_id` for Meta `eventId`; the WooCommerce thank-you
`purchase` push carries `event_id = purchase_<order_id>` on every install,
matching the server-side purchase event, so the Meta Pixel `Purchase` and
the CAPI copy dedupe without enabling `woo_enhanced_datalayer` (#139,
source-present / runtime-unverified). It reads
`marketing_trail.consent.advertising` with a missing-value default of `false`.
The Meta PageView tag accepts both `ct_page_view` from WordPress and
`page_view` from JavaScript. Google tags retain their native GTM consent
behavior.

Two rules keep the push from colliding with the Google tag (#135):

- ClickTrail pushes the Google tag's reserved field names prefixed, for
  example `ct_session_id` and `ct_session_number` (full list in
  [EVENT-PIPELINE.md](../architecture/EVENT-PIPELINE.md#datalayer-push-shape)).
  In a GA4 Event tag, a parameter named `session_id` is sent as GA4's own
  session and splits it, so map ClickTrail identity under a custom name such
  as `ct_session_id` and never use a reserved name as the parameter name.
  Before this change the pushes carried a flat `session_id`; update any GTM
  variable that read it.
- The canonical page view is pushed as `ct_page_view`, never as `page_view`.
  The Google tag sends its own `page_view`; a catch-all GA4 Event tag with
  event name `{{Event}}` must exclude `ct_page_view`, or navigations count
  more than once.

## Attribution parameters and consent

Every GA4 event tag forwards the stored attribution as event parameters:
`ct_ft_source`, `ct_ft_medium`, `ct_ft_campaign`, `ct_ft_channel`,
`ct_lt_source`, `ct_lt_medium`, `ct_lt_campaign`, `ct_lt_channel`, and
`ct_click_id`. The `ct_` prefix keeps them clear of GA4 reserved names. They
read the `DLV - ft_*` / `DLV - lt_*` variables; `ct_click_id` comes from
`JS - selected click id`, which returns the first non-empty of `gclid`,
`wbraid`, `gbraid`, `fbclid`, `msclkid`, `ttclid` (the plugin does not push
`attribution_selected_click_id` to the `dataLayer`). The GA4 `purchase` tag
still sets no session campaign fields.

The WhatsApp trigger (`LC - contact_whatsapp_start`) and its GA4 tag fire on the
`contact_whatsapp_start` event the plugin pushes when a visitor with consent
clicks a `wa.me`, `api.whatsapp.com` or `whatsapp://` link (#145). The event
also carries `link_url`, `phone` (the public business number, digits only) and,
when **Append attribution to message** is on, `ref_code` (`CT-XXXXXXXX`, the
code in the WhatsApp message). The kit does not map those three keys to GA4
parameters yet; add Data Layer Variables for them if you want them in reports.
Evidence: source-present / runtime-unverified.

GA4 only reports custom parameters once registered: in GA4 go to **Admin →
Custom definitions → Create custom dimension**, scope **Event**, and register
each `ct_*` parameter you want in reports.

Meta Pixel tags are imported with consent settings `NEEDED` for `ad_storage`
and `ad_user_data`. GTM therefore blocks them until those Consent Mode signals
are granted, so Meta gating now depends on Consent Mode signals reaching GTM
(through a CMP or the ClickTrail consent bridge). Without them the Meta tags do
not fire. Evidence: source-present / runtime-unverified; the import was not
run against a real GTM container.

## Run the local contract check

From the repository root:

```sh
node examples/validate-gtm-starter-kit.mjs
```

The check parses the real export and the synthetic fixture at
`examples/gtm-data-layer-events.json`. It verifies event IDs, consent mapping,
both page-view triggers, Meta tag count, and a purchase payload with
`transaction_id`, value, currency, and items.

## Verify in GTM Preview

Push one fixture object at a time into the site's existing `window.dataLayer`
or reproduce the same shape through the integration that owns the event.
In GTM Preview, confirm:

- `ct_page_view` and `page_view` appear as separate custom events.
- ClickTrail pushes carry `datalayer_version` `2.0.0` and no flat `session_id`, `session_number`, `client_id`, `user_id`, `engagement_time_msec`, `timestamp_micros`, `page_location` or `page_referrer`; they appear as `ct_session_id`, `ct_session_number`, and so on.
- `DLV - event_id` resolves to the fixture event ID.
- `DLV - marketing_trail.consent.advertising` is `false` when the field is
  absent and reflects the published consent source when present.
- Meta tags do not run before the selected advertising consent state allows
  them.
- Purchase data resolves from the `ecommerce` object.

Preview is local container evidence, not provider delivery evidence. Use each
provider's own test or diagnostics surface before treating a destination as
working.

## Switching "Purchase counts when" to the order is paid

ClickTrail 1.17 (spec 014) adds **Events > Conversion semantics > Purchase counts when**. Existing
installs keep "The visitor reaches the thank-you page (legacy)"; fresh installs start on "The order is
paid". Read this before switching.

1. **What does not change:** the dataLayer event is still named `purchase` and its shape is unchanged.
   A tag on the `purchase` custom event (this kit's `CE - purchase`: GA4 purchase, Google Ads purchase,
   Meta Pixel `Purchase`) needs no edit. Browser and server copies keep the same `event_id`
   (`purchase_<order_id>`), so Meta Pixel and CAPI still dedupe.
2. **What moves:** a trigger that fires on a thank-you or order-received page URL counts page visits,
   not paid orders: bank-transfer and failed-order pages, reloads, and in this kit the
   `Google Ads - Thank You Conversion` tag on `Page View - Thank You Page`. For ecommerce, move it to the
   `purchase` event trigger. For lead gen, move it to the form's lead event, or keep it knowing it
   counts page views.
3. **Order of operations:** first, in GTM, point the conversion at the `purchase` event and pause the
   thank-you page-view tag in the same published version (safe in both modes, because `purchase` fires
   in both); then switch the setting to the order is paid. Never leave a page-view conversion and a
   `purchase` conversion live for the same action, or a card order paid at checkout is counted twice.
4. **What looks different afterwards:** on-hold, pending and failed orders stop counting; cash on
   delivery counts at `processing`; the server `purchase` can arrive when an administrator marks the
   order paid, days after the visit (check the ad platform's conversion window and its dedupe on
   `event_id`); a renewal or administrator-created order counts as `order_paid`, not `purchase`.
5. **New event:** `ct_thank_you_view` is pushed on thank-you pages in every install. A trigger that
   matches every custom event sees one more event name; it carries no value.
6. **Rolling back:** set the option back to the thank-you page. Sent `purchase` events are not
   retracted. An order already counted by the server in paid mode (marker `server`) is treated as
   handled, so its thank-you page pushes no second `purchase`.
7. **Lead gen:** with the legacy "Thank-you page counts as a lead: Always", a site with a form
   integration and a matched thank-you page counts one lead at submit and another at the page. Choose
   one source per form: keep the form lead and set the page to Never, or choose "Only when no form
   submit was seen" if some forms have no integration.

## Regeneration boundary

The checked-in JSON is the import artifact. Regeneration uses:

```sh
python3 assets/build-starter-kit.py
```

Run that command only when the expected Stape reference file is present under
`assets/shopify-gtm-container-templates-master/`. This checkout currently
keeps the generated artifact but not that reference source.

## Troubleshooting

- **No custom event:** the pushed object is missing top-level `event`.
- **No Meta event ID:** `event_id` is missing or the tag mapping was overwritten.
- **Meta fires too early:** the consent variable or selected consent source is
  not controlling the tag as reviewed.
- **Duplicate page views:** GTM is injected twice or another PageView tag is
  active outside this starter kit.
- **JavaScript page view missing:** the integration emitted only
  `ct_page_view`; use the matching trigger for the event actually published.
- **GA4 credits purchases to `paypal.com` or another payment host:** GA4 starts
  a new session from the payment-host referrer on the return page. Add the
  payment domains to GA4 unwanted referrals; the starter kit's GA4 purchase tag
  does not change session source. See
  [Payment provider limitations](../reference/INTEGRATIONS.md#payment-provider-limitations).
